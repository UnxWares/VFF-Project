<?php

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * `role` et les compteurs `reputation_*` volontairement absents : un futur
     * `$user->update($request->all())` ne doit jamais pouvoir promouvoir un
     * compte (rôle posé explicitement, cf. AuthController::register).
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'bio',
        'avatar_path',
        'locale_preference',
    ];

    /** Valeurs des colonnes à zéro par défaut : un modèle tout juste créé (non relu) a déjà ses compteurs. */
    protected $attributes = [
        'reputation_applied' => 0,
        'reputation_rejected' => 0,
        'reputation_reviews' => 0,
    ];

    /**
     * Jamais sérialisés (réponse de /api/user, journaux, exports) : le secret TOTP chiffré se
     * déchiffrerait à la sérialisation, les empreintes des codes de secours et le dernier pas accepté
     * n'ont rien à faire hors du serveur.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_last_step',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'role' => UserRole::class,
        // Compteurs de réputation (ReputationCalculator) : jamais posés à la main.
        'reputation_applied' => 'integer',
        'reputation_rejected' => 'integer',
        'reputation_reviews' => 'integer',
        'last_seen_at' => 'datetime',
        'inactivity_warned_at' => 'datetime',
        'terms_accepted_at' => 'datetime',
        'suspended_at' => 'datetime',
        'suspended_until' => 'datetime',
        'api_partner_at' => 'datetime',
        // Double authentification (App\Services\Auth\TwoFactor) : secret chiffré par la clé de
        // l'application, empreintes des codes de secours, dernier pas de temps accepté.
        'two_factor_secret' => 'encrypted',
        'two_factor_confirmed_at' => 'datetime',
        'two_factor_recovery_codes' => 'array',
        'two_factor_last_step' => 'integer',
    ];

    /** Langue des courriels et notifications : celle choisie dans le profil. */
    public function preferredLocale(): string
    {
        return $this->locale_preference ?: 'fr';
    }

    /**
     * Note la visite d'un membre connecté, au plus une écriture par jour, et annule un
     * éventuel avertissement d'inactivité : revenir sur le site suffit à garder son compte.
     * Sans toucher à updated_at (ce n'est pas une modification du profil).
     */
    public function markSeen(): void
    {
        if ($this->last_seen_at?->isToday() && $this->inactivity_warned_at === null) {
            return;
        }

        $this->forceFill(['last_seen_at' => now(), 'inactivity_warned_at' => null]);
        $this->timestamps = false;
        $this->saveQuietly();
        $this->timestamps = true;
    }

    /**
     * Partenaire de l'API publique (quota le plus haut, config/api.php) : accordé par un
     * administrateur (vff:api-partner), jamais par le membre lui-même (absent de $fillable).
     */
    public function isApiPartner(): bool
    {
        return $this->api_partner_at !== null;
    }

    /**
     * Administrateur EN MESURE D'AGIR : rôle d'administrateur, et double authentification active si le
     * réglage l'impose à ce rôle (meetsTwoFactorRequirement). Toute autorisation d'administration passe
     * par ici ; le rôle seul se lit par hasAdminRole().
     */
    public function isAdmin(): bool
    {
        return $this->hasAdminRole() && $this->meetsTwoFactorRequirement();
    }

    /** Rôle d'administrateur, double authentification active ou non (dernier administrateur, console). */
    public function hasAdminRole(): bool
    {
        return $this->role === UserRole::Admin;
    }

    /**
     * Le rôle du compte exige la double authentification pour agir (UserRole::requiresTwoFactor, réglage
     * auth.two_factor.required_roles : aucun rôle par défaut).
     */
    public function requiresTwoFactor(): bool
    {
        return $this->role->requiresTwoFactor();
    }

    /** Double authentification active, ou pas exigée pour le rôle du compte. */
    public function meetsTwoFactorRequirement(): bool
    {
        return ! $this->requiresTwoFactor() || $this->hasTwoFactorEnabled();
    }

    /** Double authentification active : secret enregistré et activation confirmée par un premier code. */
    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    /**
     * Empreinte de l'état de la double authentification, gardée dans la session à la connexion
     * (EnsureTwoFactorSessionIsCurrent) : elle change à chaque activation ou désactivation, ce qui
     * ferme les autres sessions ouvertes avant le changement. Null si elle n'est pas active.
     */
    public function twoFactorFingerprint(): ?string
    {
        if (! $this->hasTwoFactorEnabled()) {
            return null;
        }

        // À la seconde près (précision de la colonne), avec le secret : une nouvelle activation, même
        // dans la même seconde, change toujours l'empreinte.
        return hash('sha256', $this->id.'|'.$this->two_factor_confirmed_at?->format('U').'|'.$this->two_factor_secret);
    }

    /**
     * Appareils dispensés du code pendant 30 jours au plus (TrustedDevices).
     *
     * @return HasMany<TwoFactorTrustedDevice, $this>
     */
    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TwoFactorTrustedDevice::class);
    }

    /**
     * Seul administrateur du site en mesure d'agir : son compte ne doit jamais être supprimé (ni par
     * lui-même, cf. UserPolicy::delete, ni pour inactivité) ni suspendu (UserPolicy::suspend),
     * sinon personne ne pourrait plus attribuer les rôles. Un autre administrateur suspendu ne
     * compte pas : il ne peut rien faire tant que sa suspension dure.
     */
    public function isLastAdmin(): bool
    {
        return $this->hasAdminRole() && ! self::query()
            ->where('role', UserRole::Admin->value)
            ->whereKeyNot($this->getKey())
            ->notSuspended()
            ->exists();
    }

    /**
     * Compte actuellement suspendu : suspension posée et pas encore échue. Une date de fin passée
     * suffit à rétablir le compte, sans tâche planifiée.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null
            && ($this->suspended_until === null || $this->suspended_until->isFuture());
    }

    /**
     * Comptes actuellement suspendus.
     *
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function suspended(Builder $query): void
    {
        $query->whereNotNull('suspended_at')
            ->where(fn (Builder $q) => $q->whereNull('suspended_until')->orWhere('suspended_until', '>', now()));
    }

    /**
     * Comptes qui ne sont pas actuellement suspendus.
     *
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function notSuspended(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('suspended_at')
            ->orWhere(fn (Builder $q) => $q->whereNotNull('suspended_until')->where('suspended_until', '<=', now())));
    }

    /** Administrateur qui a posé la suspension en cours (null s'il a supprimé son compte depuis). */
    /** @return BelongsTo<User, $this> */
    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'suspended_by');
    }

    /**
     * Notifications du site, par le modèle de l'application (purge des notifications lues après
     * 12 mois) ; unreadNotifications() et le canal `database` passent par cette relation.
     *
     * @return MorphMany<DatabaseNotification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(DatabaseNotification::class, 'notifiable')->latest();
    }

    /** @return HasMany<Contribution, $this> */
    public function contributions(): HasMany
    {
        return $this->hasMany(Contribution::class);
    }

    /** @return HasMany<Contribution, $this> */
    public function reviewedContributions(): HasMany
    {
        return $this->hasMany(Contribution::class, 'reviewed_by');
    }

    /**
     * Signalements d'erreur envoyés par le membre connecté.
     *
     * @return HasMany<ErrorReport, $this>
     */
    public function errorReports(): HasMany
    {
        return $this->hasMany(ErrorReport::class);
    }

    /**
     * Abonnements webhook du membre (section « Webhooks » du profil).
     *
     * @return HasMany<WebhookSubscription, $this>
     */
    public function webhookSubscriptions(): HasMany
    {
        return $this->hasMany(WebhookSubscription::class);
    }

    /**
     * Validateur ou administrateur EN MESURE DE RELIRE : rôle de relecteur, et double authentification
     * active si le réglage l'impose à ce rôle (meetsTwoFactorRequirement). Toute autorisation de relecture
     * passe par ici (pages /validate, mutation GraphQL, canal temps réel de la file) ; le rôle seul se lit
     * par hasReviewerRole().
     */
    public function isReviewer(): bool
    {
        return $this->hasReviewerRole() && $this->meetsTwoFactorRequirement();
    }

    /** Rôle de validateur ou d'administrateur, double authentification active ou non. */
    public function hasReviewerRole(): bool
    {
        return $this->role->isReviewer();
    }

    /**
     * Validateurs et administrateurs (UserRole::REVIEWERS).
     *
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function reviewers(Builder $query): void
    {
        $query->whereIn('role', array_map(fn (UserRole $role): string => $role->value, UserRole::REVIEWERS));
    }
}
