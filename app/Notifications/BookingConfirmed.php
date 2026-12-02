<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Services\BookingService;
use App\Services\Clock;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** F16 : la réservation est payée et confirmée. Le joueur retrouve le créneau, ce qu'il a payé et la règle des 24 heures. */
class BookingConfirmed extends Notification
{
    public function __construct(private Booking $booking, private int $paidCents)
    {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $locale = $this->locale ?? app()->getLocale();
        $start = Clock::local($this->booking->starts_at)->locale($locale);
        $free = Clock::local($this->booking->starts_at->subHours(BookingService::FREE_CANCELLATION_HOURS))->locale($locale);

        return (new MailMessage())
            ->subject(__('Votre réservation est confirmée'))
            ->line(__('Votre partie est réservée le :date à :time sur le :court.', [
                'date' => $start->isoFormat(__('dddd D MMMM YYYY')),
                'time' => $start->format('H:i'),
                'court' => $this->booking->court->name,
            ]))
            ->line(__('Vous avez payé :amount. La facture est dans votre espace.', ['amount' => number_format($this->paidCents / 100, 2, ',', ' ') . ' €']))
            ->line(__('Annulation remboursée jusqu’au :date à :time.', ['date' => $free->isoFormat(__('dddd D MMMM')), 'time' => $free->format('H:i')]))
            ->action(__('Voir ma réservation et mon QR code'), route('bookings.show', $this->booking));
    }
}
