<?php

namespace App\Notifications;

use App\Models\StoreCredit;
use App\Services\Clock;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** F15 : 30 jours avant la fin d'un avoir, le joueur est prévenu de ce qu'il lui reste. */
class CreditExpiring extends Notification
{
    public function __construct(private StoreCredit $credit)
    {
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $end = Clock::local($this->credit->expires_at)->locale($this->locale ?? app()->getLocale());

        return (new MailMessage())
            ->subject(__('Votre avoir arrive à sa fin'))
            ->line(__('Il vous reste :amount d’avoir, valable jusqu’au :date.', [
                'amount' => number_format($this->credit->remaining_cents / 100, 2, ',', ' ') . ' €',
                'date' => $end->isoFormat(__('D MMMM YYYY')),
            ]))
            ->action(__('Réserver une partie'), route('planning'))
            ->line(__('Passé cette date, il ne peut plus être utilisé.'));
    }
}
