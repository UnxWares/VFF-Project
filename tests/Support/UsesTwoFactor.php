<?php

namespace Tests\Support;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\TwoFactor\RecoveryCodes;
use App\Services\Auth\TwoFactor\Totp;

/**
 * Aides des tests de la double authentification : heure figée au milieu d'un pas de 30 s, code de
 * l'application d'un compte (pas courant ou voisin), codes de secours connus, obligation par rôle.
 */
trait UsesTwoFactor
{
    /** Heure figée au milieu d'un pas : les codes ne changent pas pendant le test. */
    protected function freezeTwoFactorClock(): void
    {
        $this->travelTo(now()->startOfMinute()->addSeconds(10));
    }

    /** Code de l'application du compte, au pas courant décalé de `$offset` pas. */
    protected function totp(User $user, int $offset = 0): string
    {
        return app(Totp::class)->code((string) $user->fresh()?->two_factor_secret, Totp::currentStep() + $offset);
    }

    /**
     * Donne au compte des codes de secours connus (rendus en clair).
     *
     * @return list<string>
     */
    protected function giveRecoveryCodes(User $user): array
    {
        $codes = RecoveryCodes::generate();
        $user->forceFill(['two_factor_recovery_codes' => RecoveryCodes::hash($codes)])->save();

        return $codes;
    }

    /** Allume l'obligation pour les validateurs et les administrateurs (réglage auth.two_factor.required_roles). */
    protected function requireTwoFactorForReviewers(): void
    {
        config(['auth.two_factor.required_roles' => array_map(fn (UserRole $r): string => $r->value, UserRole::REVIEWERS)]);
    }

    protected function memberWithTwoFactor(?string $role = null, array $attributes = []): User
    {
        $factory = User::factory()->withTwoFactor();
        if ($role !== null && $role !== 'visitor') {
            $factory = $factory->{$role}();
        }

        return $factory->create(['password' => 'password', ...$attributes]);
    }
}
