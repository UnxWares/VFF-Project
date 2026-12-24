<?php

namespace App\Services\Auth\TwoFactor;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use PragmaRX\Google2FA\Google2FA;

/**
 * Codes à usage unique fondés sur le temps (TOTP, RFC 6238), par la bibliothèque pragmarx/google2fa :
 * HMAC-SHA1, 6 chiffres, pas de 30 secondes, les réglages que lisent toutes les applications
 * d'authentification (Aegis, FreeOTP, 2FAS, Google Authenticator, Microsoft Authenticator, Bitwarden…).
 *
 * Un code est accepté pendant son pas et le pas voisin de chaque côté (±30 s : horloge du téléphone un peu
 * décalée), et seulement s'il est plus récent que le dernier code accepté du compte : un code déjà utilisé,
 * ou plus ancien, ne se rejoue pas (TwoFactorAuthentication l'enregistre de façon atomique).
 *
 * L'heure vient de `now()` (Carbon), pas de `time()` : les tests la fixent.
 */
final readonly class Totp
{
    public const DIGITS = 6;

    public const PERIOD = 30;

    /** Pas de tolérance de chaque côté du pas courant. */
    public const WINDOW = 1;

    /** Longueur du secret en caractères base32 : 32 caractères, 160 bits (RFC 4226, § 4). */
    public const SECRET_LENGTH = 32;

    public function __construct(private Google2FA $google2fa) {}

    /** Nouveau secret aléatoire (base32, générateur cryptographique de PHP). */
    public function newSecret(): string
    {
        return $this->google2fa->generateSecretKey(self::SECRET_LENGTH);
    }

    /** Pas de temps courant (nombre de périodes de 30 s depuis le 1er janvier 1970). */
    public static function currentStep(): int
    {
        return intdiv(now()->getTimestamp(), self::PERIOD);
    }

    /**
     * Pas de temps du code s'il est valable (pas courant ±1) et plus récent que `$after`, sinon null.
     * Un code qui n'a pas exactement 6 chiffres est refusé sans calcul.
     */
    public function match(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, ?int $after): ?int
    {
        if (preg_match('/^\d{'.self::DIGITS.'}$/', $code) !== 1) {
            return null;
        }

        // Avec un pas de référence (0 au lieu de null), la bibliothèque rend le pas trouvé, pas un booléen.
        $step = $this->google2fa->verifyKeyNewer($secret, $code, max(0, $after ?? 0), self::WINDOW, self::currentStep());

        return is_int($step) ? $step : null;
    }

    /** Code d'un pas (le pas courant par défaut) : tests et contrôle de l'activation. */
    public function code(#[\SensitiveParameter] string $secret, ?int $step = null): string
    {
        return $this->google2fa->oathTotp($secret, $step ?? self::currentStep());
    }

    /**
     * Adresse `otpauth://` que lisent les applications d'authentification : émetteur (VFF), compte
     * (adresse électronique du membre), secret et réglages.
     */
    public function uri(string $account, #[\SensitiveParameter] string $secret): string
    {
        return $this->google2fa->getQRCodeUrl(self::issuer(), $account, $secret);
    }

    /** Nom affiché par l'application d'authentification (APP_NAME, « VFF » par défaut). */
    public static function issuer(): string
    {
        $name = trim((string) config('app.name', 'VFF'));

        return $name === '' ? 'VFF' : $name;
    }

    /**
     * QR code de l'adresse `otpauth://`, en carrés d'un module : taille (modules par côté) et tracé SVG
     * (`d` d'un <path>), dessinés par la page sans HTML injecté. Correction d'erreur M, mode octet
     * ISO-8859-1 sans préfixe ECI (l'adresse est en ASCII : lisible par tous les lecteurs).
     *
     * @return array{size: int, path: string}
     */
    public static function qrCode(#[\SensitiveParameter] string $uri): array
    {
        $matrix = Encoder::encode($uri, ErrorCorrectionLevel::M())->getMatrix();
        $size = $matrix->getWidth();
        $path = '';
        for ($y = 0; $y < $size; $y++) {
            $x = 0;
            while ($x < $size) {
                if ($matrix->get($x, $y) !== 1) {
                    $x++;

                    continue;
                }
                $start = $x;
                while ($x < $size && $matrix->get($x, $y) === 1) {
                    $x++;
                }
                $length = $x - $start;
                $path .= "M{$start} {$y}h{$length}v1h-{$length}z";
            }
        }

        return ['size' => $size, 'path' => $path];
    }
}
