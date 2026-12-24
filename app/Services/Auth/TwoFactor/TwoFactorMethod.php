<?php

namespace App\Services\Auth\TwoFactor;

/** Second facteur accepté : code de l'application d'authentification, ou code de secours à usage unique. */
enum TwoFactorMethod: string
{
    case Totp = 'totp';
    case RecoveryCode = 'recovery_code';
}
