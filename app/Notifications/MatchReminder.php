<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Services\Clock;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** F16 : rappel du match, envoyé avant la limite d'annulation gratuite, avec le lien pour annuler. */
class MatchReminder extends Notification
{
    public function __construct(private Booking $booking)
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
            ->subject(__('Rappel : votre match approche'))
            ->line(__('Votre partie du :date à :time sur le :court approche.', [
                'date' => $start->isoFormat(__('dddd D MMMM YYYY')),
                'time' => $start->format('H:i'),
                'court' => $this->booking->court->name,
            ]))
            ->action(__('Voir ma réservation'), route('bookings.show', $this->booking))
            ->line(__('Vous pouvez encore annuler sans frais jusqu’à 24 h avant le match.'));
    }
}
