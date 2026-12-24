<?php

namespace App\Enums;

/**
 * Changement de la double authentification d'un compte, annoncé au membre par courriel
 * (App\Notifications\TwoFactorSecurityNotice) : s'il n'en est pas l'auteur, il sait que son compte est
 * attaqué et quoi faire.
 */
enum TwoFactorEvent: string
{
    case Enabled = 'enabled';
    case Disabled = 'disabled';
    /** Connexion avec un code de secours (il en reste un de moins). */
    case RecoveryCodeUsed = 'recovery_code_used';
    case RecoveryCodesRegenerated = 'recovery_codes_regenerated';
    /** Trop de codes refusés : saisie bloquée pour un temps. */
    case Locked = 'locked';
    /** Double authentification retirée en console par l'équipe (appareil et codes de secours perdus). */
    case ResetByTeam = 'reset_by_team';
}
