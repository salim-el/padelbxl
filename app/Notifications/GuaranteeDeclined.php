<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Services\Clock;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** F10 : la banque refuse le débit d'une part sur la carte de garantie. L'organisateur la règle depuis sa réservation. */
class GuaranteeDeclined extends Notification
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
            ->subject(__('Votre carte de garantie a été refusée'))
            ->line(__('Une part de :amount reste impayée pour la partie du :date à :time sur le :court.', [
                'amount' => number_format($this->shareCents / 100, 2, ',', ' ') . ' €',
                'date' => $start->isoFormat(__('dddd D MMMM YYYY')),
                'time' => $start->format('H:i'),
                'court' => $this->booking->court->name,
            ]))
            ->line(__('Votre banque a refusé le débit sur votre carte de garantie. Réglez cette part depuis votre réservation.'))
            ->action(__('Régler cette part'), route('bookings.show', $this->booking));
    }
}
