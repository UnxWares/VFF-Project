<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Appareil dispensé du code de double authentification jusqu'à `expires_at` (30 jours au plus après la
 * connexion qui l'a enregistré, App\Services\Auth\TwoFactor\TrustedDevices). Seule l'empreinte SHA-256
 * du jeton du cookie est gardée : ni adresse IP, ni navigateur. Purgé à échéance par `model:prune`
 * (routes/console.php), supprimé avec le compte.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 */
class TwoFactorTrustedDevice extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['token_hash', 'expires_at', 'last_used_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<=', now());
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
