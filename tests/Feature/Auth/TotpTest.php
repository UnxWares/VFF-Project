<?php

namespace Tests\Feature\Auth;

use App\Services\Auth\TwoFactor\RecoveryCodes;
use App\Services\Auth\TwoFactor\Totp;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Codes TOTP (RFC 6238 : vecteurs de l'annexe B, HMAC-SHA1, 6 derniers chiffres), fenêtre de ±1 pas,
 * refus d'un code pas plus récent que le dernier accepté, adresse otpauth et QR code ; forme et empreinte
 * des codes de secours.
 */
class TotpTest extends TestCase
{
    /** Secret ASCII « 12345678901234567890 » de la RFC 6238, en base32. */
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /** @return array<string, array{0: int, 1: string}> instant Unix => 6 derniers chiffres du code SHA1 de la RFC */
    public static function rfcVectors(): array
    {
        return [
            't=59' => [59, '287082'],
            't=1111111109' => [1111111109, '081804'],
            't=1111111111' => [1111111111, '050471'],
            't=1234567890' => [1234567890, '005924'],
            't=2000000000' => [2000000000, '279037'],
        ];
    }

    #[DataProvider('rfcVectors')]
    public function test_codes_follow_the_rfc_6238_vectors(int $time, string $code): void
    {
        $this->travelTo(Carbon::createFromTimestamp($time));
        $totp = app(Totp::class);

        $this->assertSame($code, $totp->code(self::RFC_SECRET));
        $this->assertSame(intdiv($time, 30), $totp->match(self::RFC_SECRET, $code, null));
    }

    public function test_a_code_is_accepted_one_step_around_now_only(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(1234567890));
        $totp = app(Totp::class);
        $step = Totp::currentStep();

        foreach ([-1, 0, 1] as $offset) {
            $this->assertSame($step + $offset, $totp->match(self::RFC_SECRET, $totp->code(self::RFC_SECRET, $step + $offset), null));
        }
        foreach ([-2, 2] as $offset) {
            $this->assertNull($totp->match(self::RFC_SECRET, $totp->code(self::RFC_SECRET, $step + $offset), null));
        }
    }

    public function test_a_code_not_newer_than_the_last_accepted_one_is_refused(): void
    {
        $this->travelTo(Carbon::createFromTimestamp(1234567890));
        $totp = app(Totp::class);
        $step = Totp::currentStep();
        $code = $totp->code(self::RFC_SECRET);

        $this->assertNull($totp->match(self::RFC_SECRET, $code, $step));
        $this->assertNull($totp->match(self::RFC_SECRET, $totp->code(self::RFC_SECRET, $step - 1), $step - 1));
        $this->assertSame($step, $totp->match(self::RFC_SECRET, $code, $step - 1));
    }

    public function test_malformed_codes_are_refused_without_computing(): void
    {
        $totp = app(Totp::class);

        foreach (['', '12345', '1234567', '12a456', ' 123456', '١٢٣٤٥٦'] as $code) {
            $this->assertNull($totp->match(self::RFC_SECRET, $code, null), $code);
        }
    }

    public function test_new_secrets_are_random_160_bit_base32_strings(): void
    {
        $totp = app(Totp::class);
        $a = $totp->newSecret();

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $a);
        $this->assertNotSame($a, $totp->newSecret());
    }

    public function test_the_otpauth_address_carries_the_settings_every_app_reads(): void
    {
        config(['app.name' => 'VFF']);
        $uri = app(Totp::class)->uri('anne@example.org', self::RFC_SECRET);

        $this->assertSame('otpauth://totp/VFF:anne%40example.org?secret='.self::RFC_SECRET.'&issuer=VFF&algorithm=SHA1&digits=6&period=30', $uri);
    }

    public function test_the_qr_code_is_a_square_path_of_whole_modules(): void
    {
        $qr = Totp::qrCode(app(Totp::class)->uri('anne@example.org', self::RFC_SECRET));

        // Taille d'une version de QR code : 21 + 4 × (version - 1).
        $this->assertSame(0, ($qr['size'] - 21) % 4);
        $this->assertGreaterThanOrEqual(25, $qr['size']);
        $this->assertMatchesRegularExpression('/^(M\d+ \d+h\d+v1h-\d+z)+$/', $qr['path']);
        // Les trois motifs de position (7 modules noirs en haut à gauche, en haut à droite) sont là.
        $this->assertStringStartsWith('M0 0h7v1h-7z', $qr['path']);
        $this->assertStringContainsString('M'.($qr['size'] - 7).' 0h7v1h-7z', $qr['path']);
    }

    public function test_recovery_codes_are_eight_distinct_unambiguous_codes(): void
    {
        $codes = RecoveryCodes::generate();

        $this->assertCount(8, $codes);
        $this->assertCount(8, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[abcdefghjkmnpqrstuvwxyz23456789]{5}-[abcdefghjkmnpqrstuvwxyz23456789]{5}$/', $code);
        }
    }

    public function test_recovery_codes_are_normalised_and_hashed(): void
    {
        $this->assertSame('k7m2px9qrt', RecoveryCodes::normalize(' K7M2P - X9QRT '));
        $this->assertNull(RecoveryCodes::normalize('k7m2p-x9qr1'));
        $this->assertNull(RecoveryCodes::normalize('k7m2p'));

        [$hash] = RecoveryCodes::hash(['k7m2p-x9qrt']);
        $this->assertTrue(Hash::check('k7m2px9qrt', $hash));
        $this->assertStringNotContainsString('k7m2p', $hash);
    }
}
