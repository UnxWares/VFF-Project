<?php

namespace App\Services\Auth\TwoFactor;

use App\Enums\AuditAction;
use App\Enums\TwoFactorEvent;
use App\Models\User;
use App\Notifications\TwoFactorSecurityNotice;
use App\Services\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limite des codes de double authentification refusés, PAR COMPTE (quelle que soit l'adresse IP) :
 * 5 refus en 15 minutes bloquent la saisie de codes jusqu'à la fin de ces 15 minutes, et 15 refus en
 * 24 heures la bloquent jusqu'à la fin de ces 24 heures. Un code à 6 chiffres essayé au hasard passe une
 * fois sur 333 000 environ (3 codes valables à la fois) : 15 essais par jour laissent moins d'une chance
 * sur 20 000 par jour à qui connaît déjà le mot de passe.
 *
 * Chaque refus est écrit dans le journal du site (compte, étape, adresse IP), et chaque blocage dans le
 * journal d'audit ; le membre est prévenu par courriel, car seul quelqu'un qui connaît son mot de passe
 * arrive à cette étape. Un code accepté remet le compteur de 15 minutes à zéro, pas celui du jour ; une
 * réinitialisation du mot de passe remet les deux à zéro (ResetTwoFactorStateAfterPasswordReset).
 */
final readonly class TwoFactorAttempts
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 900;

    public const DAILY_MAX_ATTEMPTS = 15;

    public const DAILY_DECAY_SECONDS = 86_400;

    public function __construct(private AuditLog $audit) {}

    /** Secondes de blocage restantes, ou null si le compte peut saisir un code. */
    public function lockedFor(User $user): ?int
    {
        foreach ([[self::dailyKey($user), self::DAILY_MAX_ATTEMPTS], [self::key($user), self::MAX_ATTEMPTS]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return null;
    }

    /** Code refusé : compté, journalisé ; blocage consigné et annoncé au membre quand il commence. */
    public function failed(User $user, Request $request, string $stage): void
    {
        $attempts = RateLimiter::hit(self::key($user), self::DECAY_SECONDS);
        $daily = RateLimiter::hit(self::dailyKey($user), self::DAILY_DECAY_SECONDS);

        Log::warning('Two-factor code refused', ['user_id' => $user->id, 'stage' => $stage, 'ip' => $request->ip()]);

        if ($attempts === self::MAX_ATTEMPTS || $daily === self::DAILY_MAX_ATTEMPTS) {
            $seconds = $daily >= self::DAILY_MAX_ATTEMPTS ? self::DAILY_DECAY_SECONDS : self::DECAY_SECONDS;
            Log::warning('Two-factor locked', ['user_id' => $user->id, 'stage' => $stage, 'ip' => $request->ip(), 'seconds' => $seconds]);
            $this->audit->record(AuditAction::TwoFactorLocked, $user, context: ['stage' => $stage, 'minutes' => intdiv($seconds, 60)]);
            $user->notify(new TwoFactorSecurityNotice(TwoFactorEvent::Locked, now()->toImmutable(), intdiv($seconds, 60)));
        }
    }

    /** Code accepté : le compteur de 15 minutes repart de zéro. */
    public function succeeded(User $user): void
    {
        RateLimiter::clear(self::key($user));
    }

    /** Mot de passe réinitialisé : les deux compteurs repartent de zéro. */
    public function reset(User $user): void
    {
        RateLimiter::clear(self::key($user));
        RateLimiter::clear(self::dailyKey($user));
    }

    private static function key(User $user): string
    {
        return 'two-factor|'.$user->id;
    }

    private static function dailyKey(User $user): string
    {
        return 'two-factor-day|'.$user->id;
    }
}
