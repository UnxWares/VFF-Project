<?php

namespace App\Enums;

enum UserRole: string
{
    case Visitor = 'visitor';
    case Contributor = 'contributor';
    case Validator = 'validator';
    case Admin = 'admin';

    /** Rôles qui relisent les contributions et examinent les signalements d'erreur. */
    public const REVIEWERS = [self::Validator, self::Admin];

    public function isReviewer(): bool
    {
        return in_array($this, self::REVIEWERS, true);
    }

    /**
     * Rôle pour lequel la double authentification est obligatoire pour agir (relire, administrer, créer
     * un jeton d'API) : ceux du réglage auth.two_factor.required_roles (TWO_FACTOR_REQUIRED_ROLES),
     * aucun par défaut. Tout membre peut l'activer s'il le veut.
     */
    public function requiresTwoFactor(): bool
    {
        return in_array($this->value, (array) config('auth.two_factor.required_roles', []), true);
    }
}
