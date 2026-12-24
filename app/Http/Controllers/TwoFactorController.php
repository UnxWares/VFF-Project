<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Auth\TwoFactor\RecoveryCodes;
use App\Services\Auth\TwoFactor\Totp;
use App\Services\Auth\TwoFactor\TrustedDevices;
use App\Services\Auth\TwoFactor\TwoFactorAuthentication;
use App\Services\Auth\TwoFactor\TwoFactorSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Page « Double authentification » du profil (/profile/two-factor) : activation, codes de secours,
 * désactivation, appareils de confiance. Facultative ; obligatoire pour les rôles du réglage
 * auth.two_factor.required_roles (aucun par défaut), que RequireTwoFactor y renvoie.
 *
 *   - Activer : mot de passe, puis QR code et clé en texte (montrés à la seule session qui a commencé
 *     l'activation), puis un premier code de l'application pour confirmer. Les 8 codes de secours ne sont
 *     montrés qu'une fois, juste après (donnée flash).
 *   - Renouveler les codes de secours : mot de passe et code de l'application.
 *   - Désactiver : mot de passe et code (de l'application ou de secours).
 *   - Oublier les appareils de confiance : sans confirmation, cela ne fait que redemander le code.
 *
 * Activer ou désactiver donne un nouvel identifiant à la session et ferme les autres sessions du compte
 * (EnsureTwoFactorSessionIsCurrent). Les pages ne sont jamais gardées en cache (Cache-Control: no-store).
 */
class TwoFactorController extends Controller
{
    /** Donnée flash : codes de secours à montrer une fois. */
    public const FLASH_CODES = 'two_factor_recovery_codes';

    /** Donnée flash : page à rouvrir après l'activation (relecture, administration). */
    public const FLASH_RETURN_TO = 'two_factor_return_to';

    public function show(Request $request, Totp $totp): Response
    {
        /** @var User $user */
        $user = $request->user();
        $enabled = $user->hasTwoFactorEnabled();
        $secret = $user->two_factor_secret;
        $setup = null;
        if (! $enabled && is_string($secret) && $request->session()->get(TwoFactorSession::SETUP) === $user->id) {
            $uri = $totp->uri($user->email, $secret);
            $setup = [
                'qr' => Totp::qrCode($uri),
                'secret' => trim(chunk_split($secret, 4, ' ')),
                'issuer' => Totp::issuer(),
                'account' => $user->email,
            ];
        }
        $codes = $request->session()->get(self::FLASH_CODES);
        $returnTo = $request->session()->get(self::FLASH_RETURN_TO);

        $response = Inertia::render('Auth/TwoFactor', [
            'two_factor' => [
                'enabled' => $enabled,
                'confirmed_at' => $enabled ? $user->two_factor_confirmed_at?->toIso8601String() : null,
                'required' => $user->requiresTwoFactor(),
                'recovery_codes_left' => $enabled ? RecoveryCodes::remaining($user) : 0,
                'recovery_codes_total' => RecoveryCodes::COUNT,
                'trusted_devices' => $enabled ? TrustedDevices::count($user) : 0,
                'trusted_device_days' => TrustedDevices::DAYS,
                'setup' => $setup,
                'recovery_codes' => $enabled && is_array($codes) ? array_values(array_filter($codes, 'is_string')) : null,
                'return_to' => $enabled && is_string($returnTo) && self::isLocalPath($returnTo) ? $returnTo : null,
            ],
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** Commence l'activation (mot de passe exigé) : nouveau secret, pas encore actif. */
    public function store(Request $request, TwoFactorAuthentication $twoFactor): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string', 'max:1000', 'current_password:web']], self::passwordMessages());
        /** @var User $user */
        $user = $request->user();
        if ($user->hasTwoFactorEnabled()) {
            return redirect()->route('two-factor.show');
        }

        $twoFactor->start($user);
        $request->session()->put(TwoFactorSession::SETUP, $user->id);

        return redirect()->route('two-factor.show');
    }

    /** Confirme l'activation par un premier code : double authentification active, codes de secours montrés une fois. */
    public function confirm(Request $request, TwoFactorAuthentication $twoFactor): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:16']], ['code.required' => __('two_factor.errors.code_required')]);
        /** @var User $user */
        $user = $request->user();
        if ($user->hasTwoFactorEnabled() || $request->session()->get(TwoFactorSession::SETUP) !== $user->id) {
            return redirect()->route('two-factor.show');
        }

        $codes = $twoFactor->confirm($user, $request, $data['code']);
        if ($codes === null) {
            return redirect()->route('two-factor.show');
        }

        $request->session()->forget(TwoFactorSession::SETUP);
        $returnTo = $request->session()->pull(TwoFactorSession::RETURN_TO);
        $request->session()->regenerate();
        TwoFactorSession::markState($request, $user);

        return redirect()->route('two-factor.show')
            ->with('success', __('two_factor.flash.enabled'))
            ->with(self::FLASH_CODES, $codes)
            ->with(self::FLASH_RETURN_TO, is_string($returnTo) ? $returnTo : null);
    }

    /** Abandonne une activation commencée (secret en attente effacé). */
    public function cancel(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasTwoFactorEnabled() && $user->two_factor_secret !== null) {
            $user->forceFill(['two_factor_secret' => null, 'two_factor_last_step' => null])->save();
        }
        $request->session()->forget(TwoFactorSession::SETUP);

        return redirect()->route('two-factor.show');
    }

    /** Nouveaux codes de secours (mot de passe et code de l'application exigés). */
    public function regenerate(Request $request, TwoFactorAuthentication $twoFactor): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:1000', 'current_password:web'],
            'code' => ['required', 'string', 'max:16'],
        ], [...self::passwordMessages(), 'code.required' => __('two_factor.errors.code_required')]);
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasTwoFactorEnabled()) {
            return redirect()->route('two-factor.show');
        }

        $twoFactor->verify($user, $request, $data['code'], null, 'regenerate', allowRecovery: false);
        $codes = $twoFactor->regenerateRecoveryCodes($user);

        return redirect()->route('two-factor.show')
            ->with('success', __('two_factor.flash.regenerated'))
            ->with(self::FLASH_CODES, $codes);
    }

    /** Désactive la double authentification (mot de passe et code, de l'application ou de secours). */
    public function destroy(Request $request, TwoFactorAuthentication $twoFactor): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'max:1000', 'current_password:web'],
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ], self::passwordMessages());
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasTwoFactorEnabled()) {
            return redirect()->route('two-factor.show');
        }
        if (blank($data['code'] ?? null) && blank($data['recovery_code'] ?? null)) {
            return back()->withErrors(['code' => __('two_factor.errors.code_required')]);
        }

        $twoFactor->verify($user, $request, $data['code'] ?? null, $data['recovery_code'] ?? null, 'disable');
        $twoFactor->disable($user);
        $request->session()->regenerate();
        TwoFactorSession::markState($request, $user);

        return redirect()->route('two-factor.show')
            ->with('success', __($user->requiresTwoFactor() ? 'two_factor.flash.disabled_required' : 'two_factor.flash.disabled'))
            ->withCookie(TrustedDevices::forgetCookie());
    }

    /** Oublie les appareils de confiance du compte : le code sera de nouveau demandé partout. */
    public function forgetDevices(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        TrustedDevices::forgetAll($user);

        return redirect()->route('two-factor.show')
            ->with('success', __('two_factor.flash.devices_forgotten'))
            ->withCookie(TrustedDevices::forgetCookie());
    }

    /** @return array<string, string> */
    private static function passwordMessages(): array
    {
        return [
            'password.required' => __('two_factor.errors.password_required'),
            'password.current_password' => __('two_factor.errors.password_wrong'),
        ];
    }

    /** Adresse du site (chemin absolu, pas d'autre hôte). */
    private static function isLocalPath(string $path): bool
    {
        return str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '\\');
    }
}
