<?php

namespace App\Http\Controllers;

use App\Enums\LegalDocument;
use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\TwoFactor\TrustedDevices;
use App\Services\Auth\TwoFactor\TwoFactorSession;
use App\Support\Auth\AccountRules;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Authentification web (session Inertia, pas d'API tokens).
 *
 * Stratégie :
 *   - Auth via guard `web` (session standard Laravel).
 *   - À l'inscription, on attribue d'office le rôle `visitor`. La progression
 *     vers `contributor` etc. se fera plus tard via le système de réputation.
 *   - Régénération de session systématique après auth pour limiter le risque
 *     de session fixation.
 *   - L'inscription exige la case d'acceptation des CGU ; la date et la version acceptée
 *     (config/legal.php) sont enregistrées avec le compte et figurent dans l'export de ses données.
 *   - Connexion limitée à MAX_LOGIN_ATTEMPTS échecs par minute pour un couple
 *     e-mail + IP (force brute), comme le LoginRequest de Breeze.
 *   - Double authentification active : la connexion se fait en deux temps. Le mot de passe juste ne
 *     connecte pas encore ; la session (nouvel identifiant) retient le compte en attente et la page du
 *     code s'ouvre (TwoFactorChallengeController), sauf depuis un appareil de confiance
 *     (TrustedDevices, 30 jours au plus).
 */
class AuthController extends Controller
{
    /** Échecs de connexion tolérés par minute pour un même e-mail depuis une même IP. */
    public const MAX_LOGIN_ATTEMPTS = 5;

    /** Durée de « se souvenir de moi » pour un validateur ou un administrateur : 30 jours. */
    public const PRIVILEGED_REMEMBER_MINUTES = 30 * 24 * 60;

    public function showLogin(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function showRegister(): Response
    {
        return Inertia::render('Auth/Register');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:1000'],
        ]);

        $remember = (bool) $request->boolean('remember');

        // Avant : aucune limite, la force brute sur /login était illimitée.
        $throttleKey = 'login|'.Str::transliterate(Str::lower($credentials['email'])).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($throttleKey)]),
            ]);
        }

        // Mot de passe vérifié sans connecter (délai constant de Laravel, comme Auth::attempt) : la
        // connexion n'a lieu qu'une fois le second facteur vérifié, s'il est actif.
        $guard = self::sessionGuard();
        $user = $guard->validate($credentials) ? $guard->getLastAttempted() : null;
        if (! $user instanceof User) {
            RateLimiter::hit($throttleKey, 60);

            return back()
                ->withErrors(['email' => __('auth.failed')])
                ->onlyInput('email');
        }

        RateLimiter::clear($throttleKey);
        if (config('hashing.rehash_on_login', true)) {
            $guard->getProvider()->rehashPasswordIfRequired($user, $credentials);
        }

        if ($user->hasTwoFactorEnabled() && ! TrustedDevices::recognises($request, $user)) {
            TwoFactorSession::startPending($request, $user, $remember);

            return redirect()->route('two-factor.challenge');
        }

        self::completeLogin($request, $user, $remember);

        return redirect()->intended(route('home'));
    }

    /**
     * Connecte le compte (mot de passe et, s'il est actif, second facteur vérifiés) : nouvel identifiant
     * de session, état de la double authentification retenu (EnsureTwoFactorSessionIsCurrent).
     * « Se souvenir de moi » d'un validateur ou d'un administrateur dure 30 jours au plus, au lieu des
     * 400 jours de Laravel : un cookie de connexion durable ouvre la relecture et l'administration.
     */
    public static function completeLogin(Request $request, User $user, bool $remember): void
    {
        $guard = self::sessionGuard();
        if ($remember && $user->hasReviewerRole()) {
            $guard->setRememberDuration(self::PRIVILEGED_REMEMBER_MINUTES);
        }
        $guard->login($user, $remember);
        TwoFactorSession::forgetPending($request);
        $request->session()->regenerate();
        TwoFactorSession::markState($request, $user);
    }

    private static function sessionGuard(): SessionGuard
    {
        return Auth::guard('web');
    }

    public function register(Request $request): RedirectResponse
    {
        $data = $request->validate([
            ...AccountRules::newAccount(),
            'accept_terms' => ['accepted'],
        ], [
            'accept_terms.accepted' => __('auth.errors.terms_required'),
        ]);

        // `role` n'est pas affectable en masse (User::$fillable) : posé explicitement.
        $user = (new User)->forceFill([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'], // hashed cast in User model
            'role' => UserRole::Visitor->value,
            'locale_preference' => app()->getLocale(),
            'terms_accepted_at' => now(),
            'terms_version' => LegalDocument::UseConditions->currentVersion(),
        ]);
        $user->save();

        self::completeLogin($request, $user, false);

        return redirect()->route('home')
            ->with('success', __('auth.registered'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
