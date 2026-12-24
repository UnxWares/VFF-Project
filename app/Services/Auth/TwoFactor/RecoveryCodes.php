<?php

namespace App\Services\Auth\TwoFactor;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Codes de secours de la double authentification : 8 codes à usage unique, montrés une seule fois au
 * membre (activation, renouvellement), pour se connecter sans son application d'authentification.
 *
 * Un code : 10 caractères tirés d'un alphabet de 31 signes sans ambiguïté à la lecture (ni i, l, o, 0,
 * 1), soit environ 49 bits, montré en deux groupes (`k7m2p-x9qrt`). La base n'en garde que l'empreinte
 * (Hash::make : sel et coût du hachage des mots de passe), jamais le code. Un code utilisé est retiré de
 * la liste sous verrou de la ligne du compte : deux envois simultanés du même code n'en passent qu'un.
 */
final class RecoveryCodes
{
    public const COUNT = 8;

    public const LENGTH = 10;

    public const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /**
     * Nouveaux codes, en clair, à montrer une fois.
     *
     * @return list<string>
     */
    public static function generate(): array
    {
        $codes = [];
        $max = strlen(self::ALPHABET) - 1;
        while (count($codes) < self::COUNT) {
            $code = '';
            for ($i = 0; $i < self::LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, $max)];
            }
            $codes[$code] = substr($code, 0, 5).'-'.substr($code, 5);
        }

        return array_values($codes);
    }

    /**
     * Code saisi ramené à sa forme enregistrée (minuscules, sans espace ni tiret), ou null s'il ne peut
     * pas être un code de secours (longueur, signe hors de l'alphabet) : refusé sans calcul d'empreinte.
     */
    public static function normalize(#[\SensitiveParameter] string $input): ?string
    {
        $code = strtolower((string) preg_replace('/[\s\-]+/u', '', $input));

        return strlen($code) === self::LENGTH && strspn($code, self::ALPHABET) === self::LENGTH ? $code : null;
    }

    /**
     * Empreintes des codes à enregistrer.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public static function hash(#[\SensitiveParameter] array $codes): array
    {
        return array_map(fn (string $code): string => Hash::make((string) self::normalize($code)), $codes);
    }

    /** Codes encore valables du compte. */
    public static function remaining(User $user): int
    {
        return count((array) $user->two_factor_recovery_codes);
    }

    /**
     * Utilise un code de secours : vrai s'il était valable, et il ne l'est plus. Relu sous verrou de la
     * ligne du compte (lockForUpdate), retiré dans la même transaction.
     */
    public static function consume(User $user, #[\SensitiveParameter] string $input): bool
    {
        $code = self::normalize($input);
        if ($code === null) {
            return false;
        }

        return DB::transaction(function () use ($user, $code): bool {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if ($locked === null || ! $locked->hasTwoFactorEnabled()) {
                return false;
            }
            $hashes = array_values((array) $locked->two_factor_recovery_codes);
            foreach ($hashes as $index => $hash) {
                if (is_string($hash) && Hash::check($code, $hash)) {
                    array_splice($hashes, $index, 1);
                    $locked->forceFill(['two_factor_recovery_codes' => $hashes])->save();
                    $user->setRawAttributes($locked->getAttributes(), true);

                    return true;
                }
            }

            return false;
        });
    }
}
