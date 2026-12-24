<?php

namespace App\Services\Auth\TwoFactor;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Ce que la session retient de la double authentification :
 *
 *   - la connexion en attente du code (PENDING) : le mot de passe est juste, le membre n'est pas encore
 *     connecté ; compte, case « se souvenir de moi » et échéance (10 minutes) ;
 *   - l'empreinte de l'état de la double authentification au moment de la connexion (STATE,
 *     User::twoFactorFingerprint) : EnsureTwoFactorSessionIsCurrent ferme une session ouverte avant une
 *     activation ou une désactivation faite ailleurs ;
 *   - l'adresse à rouvrir après l'activation (RETURN_TO), quand RequireTwoFactor y a renvoyé le membre ;
 *   - l'activation commencée dans cette session (SETUP) : le secret en attente n'est montré qu'à elle.
 */
final class TwoFactorSession
{
    public const PENDING = 'two_factor.pending';

    public const STATE = 'two_factor.state';

    public const RETURN_TO = 'two_factor.return_to';

    public const SETUP = 'two_factor.setup';

    /** Délai pour saisir le code après le mot de passe, en secondes. */
    public const PENDING_SECONDS = 600;

    /** Mot de passe juste, code attendu : rien n'est encore connecté. Nouvel identifiant de session. */
    public static function startPending(Request $request, User $user, bool $remember): void
    {
        $request->session()->put(self::PENDING, [
            'id' => (int) $user->id,
            'remember' => $remember,
            'expires_at' => now()->getTimestamp() + self::PENDING_SECONDS,
        ]);
        $request->session()->regenerate();
    }

    /** Compte de la connexion en attente, ou null (aucune, échue, compte disparu ou sans double authentification). */
    public static function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending) || ! is_int($pending['id'] ?? null) || ! is_int($pending['expires_at'] ?? null)
            || $pending['expires_at'] <= now()->getTimestamp()) {
            self::forgetPending($request);

            return null;
        }

        $user = User::query()->find($pending['id']);
        if (! $user instanceof User || ! $user->hasTwoFactorEnabled()) {
            self::forgetPending($request);

            return null;
        }

        return $user;
    }

    public static function pendingRemember(Request $request): bool
    {
        return (bool) ($request->session()->get(self::PENDING)['remember'] ?? false);
    }

    public static function forgetPending(Request $request): void
    {
        $request->session()->forget(self::PENDING);
    }

    /** Note dans la session l'état de la double authentification du compte connecté. */
    public static function markState(Request $request, User $user): void
    {
        $request->session()->put(self::STATE, $user->twoFactorFingerprint());
    }

    /** La session a-t-elle été ouverte dans l'état actuel de la double authentification du compte ? */
    public static function stateIsCurrent(Request $request, User $user): bool
    {
        $stored = $request->session()->get(self::STATE);

        return hash_equals((string) $user->twoFactorFingerprint(), is_string($stored) ? $stored : '');
    }
}
