<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\BookingPlayer;
use App\Services\Clock;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** F14 : la partie est déplacée. Le joueur apprend le nouveau créneau, sa part (F10) et ce qui lui est remboursé (F16). */
class MatchMoved extends Notification
{
    /**
     * @param  string  $from  ancien créneau, par exemple « Terrain 1 – 23/10/2026 19:30 »
     * @param  int  $refundedCents  ce que le joueur qui avait déjà payé récupère
     */
    public function __construct(private Booking $booking, private BookingPlayer $player, private string $from, private int $refundedCents)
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
        $mail = (new MailMessage())
            ->subject(__('Votre partie est déplacée'))
            ->line(__('Votre partie (:from) est déplacée au :date à :time sur le :court.', [
                'from' => $this->from,
                'date' => $start->isoFormat(__('dddd D MMMM YYYY')),
                'time' => $start->format('H:i'),
                'court' => $this->booking->court->name,
            ]))
            ->line(__('Votre part : :amount.', ['amount' => number_format($this->player->share_cents / 100, 2, ',', ' ') . ' €']));
        if ($this->refundedCents > 0) {
            $mail->line(__('Vous êtes remboursé de :amount.', ['amount' => number_format($this->refundedCents / 100, 2, ',', ' ') . ' €']));
        }

        // Part encore due : le lien de l'invitation. Part réglée : le QR code suit déjà le nouveau créneau.
        return $this->player->status === 'invited'
            ? $mail->action(__('Payer ma part'), route('bookings.share', $this->booking))
            : $mail->line(__('Votre QR code vaut pour le nouveau créneau.'))->action(__('Voir mes réservations'), route('bookings.index'));
    }
}
