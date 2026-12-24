<?php

namespace App\Services\Auth\TwoFactor;

use App\Enums\AuditAction;
use App\Enums\TwoFactorEvent;
use App\Models\User;
use App\Notifications\TwoFactorSecurityNotice;
use App\Services\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Double authentification d'un compte : vérification d'un code (application d'authentification ou code
 * de secours) et cycle de vie (activation en deux temps, codes de secours, désactivation, remise à zéro
 * par l'équipe). Chaque changement est consigné dans le journal d'audit et annoncé au membre par courriel.
 *
 * Activer ou désactiver change aussi le jeton « se souvenir de moi » du compte (les cookies de connexion
 * durable déjà posés ne valent plus) et l'empreinte de l'état gardée par les sessions
 * (User::twoFactorFingerprint) : les autres sessions ouvertes sont fermées à leur requête suivante.
 */
final readonly class TwoFactorAuthentication
{
    public function __construct(
        private Totp $totp,
        private TwoFactorAttempts $attempts,
        private AuditLog $audit,
    ) {}

    /**
     * Vérifie le second facteur saisi : code de l'application (6 chiffres) ou, si `$allowRecovery`, code
     * de secours. Rend la méthode acceptée ; sinon lève une erreur de validation sur le champ saisi
     * (code faux, ou saisie bloquée après trop d'essais, AVANT tout calcul).
     *
     * @throws ValidationException
     */
    public function verify(User $user, Request $request, ?string $code, ?string $recoveryCode, string $stage, bool $allowRecovery = true): TwoFactorMethod
    {
        $useRecovery = $allowRecovery && $recoveryCode !== null && trim($recoveryCode) !== '';
        $field = $useRecovery ? 'recovery_code' : 'code';

        if (($seconds = $this->attempts->lockedFor($user)) !== null) {
            throw ValidationException::withMessages([$field => trans_choice('two_factor.errors.locked', (int) ceil($seconds / 60), ['minutes' => (int) ceil($seconds / 60)])]);
        }

        $method = null;
        if ($useRecovery) {
            $method = RecoveryCodes::consume($user, (string) $recoveryCode) ? TwoFactorMethod::RecoveryCode : null;
        } elseif ($code !== null && $this->acceptCode($user, preg_replace('/\s+/', '', $code) ?? '')) {
            $method = TwoFactorMethod::Totp;
        }

        if ($method === null) {
            $this->attempts->failed($user, $request, $stage);
            throw ValidationException::withMessages([$field => __($useRecovery ? 'two_factor.errors.invalid_recovery' : 'two_factor.errors.invalid_code')]);
        }

        $this->attempts->succeeded($user);
        if ($method === TwoFactorMethod::RecoveryCode) {
            $remaining = RecoveryCodes::remaining($user);
            $this->audit->record(AuditAction::TwoFactorRecoveryCodeUsed, $user, context: ['remaining' => $remaining, 'stage' => $stage]);
            $user->notify(new TwoFactorSecurityNotice(TwoFactorEvent::RecoveryCodeUsed, now()->toImmutable(), $remaining));
        }

        return $method;
    }

    /**
     * Code de l'application du compte (double authentification active) : valable (pas courant ±1) et plus
     * récent que le dernier accepté. Le pas est enregistré par une seule mise à jour conditionnelle : deux
     * envois simultanés du même code n'en acceptent qu'un.
     */
    private function acceptCode(User $user, #[\SensitiveParameter] string $code): bool
    {
        $secret = $user->two_factor_secret;
        if (! $user->hasTwoFactorEnabled() || ! is_string($secret)) {
            return false;
        }

        $step = $this->totp->match($secret, $code, $user->two_factor_last_step);

        return $step !== null && $this->recordStep($user, $step);
    }

    /** Enregistre le pas accepté s'il est plus récent que le dernier (vrai), sinon refuse (rejeu). */
    private function recordStep(User $user, int $step): bool
    {
        $updated = User::query()->whereKey($user->getKey())
            ->where(fn ($q) => $q->whereNull('two_factor_last_step')->orWhere('two_factor_last_step', '<', $step))
            ->update(['two_factor_last_step' => $step]);
        if ($updated !== 1) {
            return false;
        }
        $user->forceFill(['two_factor_last_step' => $step])->syncOriginalAttribute('two_factor_last_step');

        return true;
    }

    /**
     * Commence l'activation : nouveau secret, enregistré chiffré, pas encore actif (activation à confirmer
     * par un premier code). Une activation commencée puis abandonnée ne change rien à la connexion.
     */
    public function start(User $user): string
    {
        $secret = $this->totp->newSecret();
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();

        return $secret;
    }

    /**
     * Confirme l'activation par un premier code du secret en attente : la double authentification devient
     * active, avec 8 codes de secours (rendus en clair, à montrer une fois). Null si le code est faux
     * (compté dans la limite des essais) ou s'il n'y a pas d'activation en attente.
     *
     * @return list<string>|null
     *
     * @throws ValidationException
     */
    public function confirm(User $user, Request $request, string $code): ?array
    {
        $secret = $user->two_factor_secret;
        if ($user->hasTwoFactorEnabled() || ! is_string($secret)) {
            return null;
        }

        if (($seconds = $this->attempts->lockedFor($user)) !== null) {
            throw ValidationException::withMessages(['code' => trans_choice('two_factor.errors.locked', (int) ceil($seconds / 60), ['minutes' => (int) ceil($seconds / 60)])]);
        }
        $step = $this->totp->match($secret, preg_replace('/\s+/', '', $code) ?? '', null);
        if ($step === null) {
            $this->attempts->failed($user, $request, 'setup');
            throw ValidationException::withMessages(['code' => __('two_factor.errors.invalid_code')]);
        }
        $this->attempts->succeeded($user);

        $codes = RecoveryCodes::generate();
        DB::transaction(function () use ($user, $step, $codes): void {
            $user->forceFill([
                'two_factor_confirmed_at' => now(),
                'two_factor_last_step' => $step,
                'two_factor_recovery_codes' => RecoveryCodes::hash($codes),
                'remember_token' => Str::random(60),
            ])->save();
            TrustedDevices::forgetAll($user);
            $this->audit->record(AuditAction::TwoFactorEnabled, $user);
            $user->notify(new TwoFactorSecurityNotice(TwoFactorEvent::Enabled, now()->toImmutable()));
        });

        return $codes;
    }

    /**
     * Nouveaux codes de secours : les anciens ne valent plus.
     *
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = RecoveryCodes::generate();
        DB::transaction(function () use ($user, $codes): void {
            $user->forceFill(['two_factor_recovery_codes' => RecoveryCodes::hash($codes)])->save();
            $this->audit->record(AuditAction::TwoFactorRecoveryCodesRegenerated, $user);
            $user->notify(new TwoFactorSecurityNotice(TwoFactorEvent::RecoveryCodesRegenerated, now()->toImmutable()));
        });

        return $codes;
    }

    /** Désactive la double authentification à la demande du membre (mot de passe et code vérifiés avant). */
    public function disable(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $this->clear($user);
            $this->audit->record(AuditAction::TwoFactorDisabled, $user);
            $user->notify(new TwoFactorSecurityNotice(TwoFactorEvent::Disabled, now()->toImmutable()));
        });
    }

    /**
     * Retire la double authentification d'un membre qui a perdu son appareil et ses codes de secours,
     * en console (vff:two-factor-reset), après vérification de son identité par l'équipe.
     */
    public function resetByTeam(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $this->clear($user);
            $this->attempts->reset($user);
            $this->audit->record(AuditAction::TwoFactorReset, context: ['account_id' => $user->id]);
            $user->notify(new TwoFactorSecurityNotice(TwoFactorEvent::ResetByTeam, now()->toImmutable()));
        });
    }

    private function clear(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
            'remember_token' => Str::random(60),
        ])->save();
        TrustedDevices::forgetAll($user);
    }
}
