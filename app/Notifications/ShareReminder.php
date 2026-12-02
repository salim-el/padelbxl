<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Services\Clock;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** F10 : rappel à 48 h. La part du partenaire n'est pas encore payée ; à 24 h, l'organisateur la règle. */
class ShareReminder extends Notification
{
    public function __construct(private Booking $booking, private int $shareCents)
    {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $start = Clock::local($this->booking->starts_at)->locale($this->locale ?? app()->getLocale());

        return (new MailMessage())
            ->subject(__('Rappel : votre part n’est pas encore payée'))
            ->line(__('Votre part de :amount pour la partie du :date à :time sur le :court n’est pas encore payée.', [
                'amount' => number_format($this->shareCents / 100, 2, ',', ' ') . ' €',
                'date' => $start->isoFormat(__('dddd D MMMM YYYY')),
                'time' => $start->format('H:i'),
                'court' => $this->booking->court->name,
            ]))
            ->action(__('Payer ma part'), route('bookings.share', $this->booking))
            ->line(__('Sans paiement 24 h avant le match, l’organisateur règle votre part.'));
    }
}
