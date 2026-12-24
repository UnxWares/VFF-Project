<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\TwoFactor\TwoFactorAuthentication;
use Illuminate\Console\Command;

/**
 * Retire la double authentification d'un compte dont le titulaire a perdu son application
 * d'authentification ET ses codes de secours. Réservé à l'équipe, en console, APRÈS avoir vérifié
 * l'identité du demandeur par un autre moyen que le compte (réponse depuis l'adresse du compte, par
 * exemple) : sinon, cette commande serait la porte d'entrée d'une usurpation.
 *
 *   php artisan vff:two-factor-reset prenom.nom@exemple.fr
 *   php artisan vff:two-factor-reset 42
 *
 * Confirmation demandée (jamais sans terminal). Secret, codes de secours et appareils de confiance
 * effacés, cookies de connexion durable invalidés, blocage levé ; journal d'audit (identifiant du
 * compte seulement) et courriel au membre. Si le réglage auth.two_factor.required_roles l'impose à son
 * rôle, le compte devra la réactiver pour relire ou administrer.
 */
class TwoFactorReset extends Command
{
    protected $signature = 'vff:two-factor-reset
        {account : Numéro ou adresse électronique du compte}';

    protected $description = 'Retire la double authentification d\'un compte (appareil et codes de secours perdus, identité vérifiée)';

    public function handle(TwoFactorAuthentication $twoFactor): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Commande interactive : lancez-la dans un terminal, sans --no-interaction.');

            return self::FAILURE;
        }

        $needle = trim((string) $this->argument('account'));
        $user = ctype_digit($needle)
            ? User::query()->find((int) $needle)
            : User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($needle)])->first();
        if ($user === null) {
            $this->error('Aucun compte ne correspond.');

            return self::FAILURE;
        }

        if ($user->two_factor_secret === null) {
            $this->info(sprintf('Le compte n° %d n\'a pas de double authentification : rien à faire.', $user->id));

            return self::SUCCESS;
        }

        $question = sprintf('Retirer la double authentification du compte n° %d (« %s », rôle : %s) ? Identité vérifiée hors du site ?', $user->id, $user->name, $user->role->value);
        if (! $this->confirm($question, false)) {
            $this->warn('Aucun changement.');

            return self::FAILURE;
        }

        $twoFactor->resetByTeam($user);
        $this->info(sprintf('Double authentification retirée du compte n° %d ; le membre est prévenu par courriel.', $user->id));
        if ($user->requiresTwoFactor()) {
            $this->line('Ce compte devra la réactiver pour relire ou administrer.');
        }

        return self::SUCCESS;
    }
}
