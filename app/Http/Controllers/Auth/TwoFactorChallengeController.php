<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Controller;
use App\Services\Auth\TwoFactor\RecoveryCodes;
use App\Services\Auth\TwoFactor\TrustedDevices;
use App\Services\Auth\TwoFactor\TwoFactorAuthentication;
use App\Services\Auth\TwoFactor\TwoFactorMethod;
use App\Services\Auth\TwoFactor\TwoFactorSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second temps de la connexion (double authentification active) : le mot de passe est juste
 * (AuthController::login), la session retient le compte en attente pendant 10 minutes. Le membre saisit
 * le code de son application d'authentification, ou un code de secours ; il peut demander que ce
 * navigateur ne lui demande plus de code pendant 30 jours (TrustedDevices).
 *
 * Code accepté : connexion, nouvel identifiant de session, retour à la page demandée avant la connexion.
 * Code refusé : compté par compte (TwoFactorAttempts : blocage après 5 refus en 15 minutes ou 15 en un
 * jour), et par adresse IP (limiteur `auth-two-factor-ip`).
 */
class TwoFactorChallengeController extends Controller
{
    public function show(Request $request): Response
    {
        if (TwoFactorSession::pendingUser($request) === null) {
            return redirect()->route('login')->with('success', __('two_factor.challenge.expired'));
        }

        $response = Inertia::render('Auth/TwoFactorChallenge', [
            'trusted_device_days' => TrustedDevices::DAYS,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function store(Request $request, TwoFactorAuthentication $twoFactor): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
            'trust_device' => ['sometimes', 'boolean'],
        ]);

        $user = TwoFactorSession::pendingUser($request);
        if ($user === null) {
            return redirect()->route('login')->with('success', __('two_factor.challenge.expired'));
        }
        if (blank($data['code'] ?? null) && blank($data['recovery_code'] ?? null)) {
            return back()->withErrors(['code' => __('two_factor.errors.code_required')]);
        }

        $method = $twoFactor->verify($user, $request, $data['code'] ?? null, $data['recovery_code'] ?? null, 'login');

        $remember = TwoFactorSession::pendingRemember($request);
        AuthController::completeLogin($request, $user, $remember);

        $response = redirect()->intended(route('home'));
        if ($method === TwoFactorMethod::RecoveryCode) {
            $response->with('success', trans_choice('two_factor.challenge.recovery_used', RecoveryCodes::remaining($user), ['count' => RecoveryCodes::remaining($user)]));
        }
        if ($request->boolean('trust_device')) {
            $response->withCookie(TrustedDevices::remember($user));
        }

        return $response;
    }
}
