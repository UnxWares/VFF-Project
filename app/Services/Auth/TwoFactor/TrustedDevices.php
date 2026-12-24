<?php

namespace App\Services\Auth\TwoFactor;

use App\Models\TwoFactorTrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie as CookieJar;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * « Faire confiance à cet appareil » : après un code accepté, la connexion depuis ce navigateur ne
 * demande plus que le mot de passe pendant 30 jours au plus (jamais prolongés par l'usage).
 *
 * Pourquoi c'est sûr : le mot de passe reste exigé à chaque connexion ; le jeton est aléatoire (64
 * signes), lié à un seul compte, envoyé dans un cookie chiffré par la clé de l'application, inaccessible
 * aux scripts (HttpOnly), réservé à HTTPS en production (session.secure), au même site (SameSite=Strict)
 * et à la seule adresse /login (le reste du site ne le reçoit jamais). La base n'en garde que l'empreinte
 * SHA-256 : une copie de la base ne permet pas de fabriquer le cookie. Chaque appareil se révoque côté
 * serveur : bouton « Oublier les appareils » du profil, désactivation de la double authentification,
 * réinitialisation du mot de passe, remise à zéro par l'équipe. 10 appareils au plus par compte.
 */
final class TrustedDevices
{
    public const COOKIE = 'vff_trusted_device';

    public const DAYS = 30;

    public const MAX_PER_ACCOUNT = 10;

    /** Seule adresse qui reçoit le cookie : la connexion par mot de passe. */
    public const PATH = '/login';

    /** Enregistre l'appareil pour le compte et rend le cookie à poser. */
    public static function remember(User $user): Cookie
    {
        $token = Str::random(64);
        $user->trustedDevices()->where('expires_at', '<=', now())->delete();
        $user->trustedDevices()->create([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(self::DAYS),
        ]);
        // Au-delà du nombre maximal, les plus anciens sont oubliés.
        $keep = $user->trustedDevices()->orderByDesc('id')->limit(self::MAX_PER_ACCOUNT)->pluck('id');
        $user->trustedDevices()->whereNotIn('id', $keep)->delete();

        return CookieJar::make(self::COOKIE, $token, self::DAYS * 24 * 60, self::PATH, null, config('session.secure'), true, false, 'strict');
    }

    /** Le navigateur présente-t-il un jeton valable de ce compte ? */
    public static function recognises(Request $request, User $user): bool
    {
        $token = $request->cookie(self::COOKIE);
        if (! is_string($token) || strlen($token) !== 64) {
            return false;
        }

        $device = $user->trustedDevices()
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->first();
        if ($device === null) {
            return false;
        }
        $device->forceFill(['last_used_at' => now()])->save();

        return true;
    }

    /** Appareils encore valables du compte. */
    public static function count(User $user): int
    {
        return $user->trustedDevices()->where('expires_at', '>', now())->count();
    }

    /** Oublie tous les appareils du compte (nombre oublié). */
    public static function forgetAll(User $user): int
    {
        return (int) TwoFactorTrustedDevice::query()->where('user_id', $user->id)->delete();
    }

    /** Cookie qui efface celui de ce navigateur. */
    public static function forgetCookie(): Cookie
    {
        return CookieJar::forget(self::COOKIE, self::PATH);
    }
}
