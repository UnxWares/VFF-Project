<?php

namespace App\Notifications;

use App\Enums\TwoFactorEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Courriel d'alerte de sécurité : double authentification activée, désactivée (par le membre ou par
 * l'équipe), connexion avec un code de secours, codes de secours renouvelés, saisie de codes bloquée.
 * Date et heure (Europe/Paris) de l'événement, et ce qu'il faut faire si le membre n'en est pas
 * l'auteur. Ni adresse IP, ni appareil, ni code.
 *
 * Envoyé par la file d'attente des notifications, après la validation de la transaction : une
 * messagerie en panne n'empêche ni la connexion ni le changement.
 */
class TwoFactorSecurityNotice extends ServiceNotification implements ShouldQueue
{
    use Queueable;

    /** Essais d'un courriel avant de le tenir pour échoué (table failed_jobs). */
    public int $tries = 3;

    /**
     * @param  int|null  $detail  minutes de blocage (Locked) ou codes de secours restants (RecoveryCodeUsed)
     */
    public function __construct(
        public readonly TwoFactorEvent $event,
        public readonly CarbonImmutable $at,
        public readonly ?int $detail = null,
    ) {
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $local = $this->at->setTimezone('Europe/Paris');
        $key = 'two_factor.mail.'.$this->event->value;

        // Accord du nombre (codes restants, minutes) : les phrases sans nombre n'ont qu'une forme.
        return $this->message($notifiable)
            ->subject(__($key.'.subject'))
            ->line(trans_choice($key.'.line', $this->detail ?? 1, [
                'date' => $this->longDate($local),
                'time' => $local->format('H:i'),
                'minutes' => $this->detail ?? 0,
                'remaining' => $this->detail ?? 0,
            ]))
            ->line(__('two_factor.mail.not_you'))
            ->action(__('two_factor.mail.action'), route('two-factor.show'));
    }
}
