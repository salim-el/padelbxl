<?php

namespace App\Services;

use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Payment;
use App\Models\StoreCreditUsage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;

/**
 * Facture ou note de crédit en PDF, le document du joueur particulier. Mêmes données que UblInvoice :
 * le vendeur vient du .env, le client et les lignes sont figés sur la facture au moment du paiement.
 */
class InvoicePdf
{
    public function render(Invoice $invoice, ?CreditNote $note = null): string
    {
        return Pdf::loadHTML($this->html($invoice, $note))
            ->setOption('isFontSubsettingEnabled', true)->output(); // seuls les caractères utilisés de la police : 20 Ko au lieu de 850
    }

    /**
     * Le document en HTML, dans la langue de la requête (fr, nl ou en). Les libellés des lignes restent ceux figés
     * à l'émission : le texte d'une facture émise ne change pas.
     */
    public function html(Invoice $invoice, ?CreditNote $note = null): string
    {
        $lines = InvoiceLine::where('invoice_id', $invoice->id)->orderBy('id')->get();
        $payment = Payment::find($invoice->payment_id);
        // Une ligne de TVA par taux : 6 % pour le terrain, 21 % pour le matériel.
        $rates = $lines->groupBy(fn (InvoiceLine $l) => (string) $l->vat_rate)
            ->map(fn ($group) => ['net' => $group->sum('net_cents'), 'vat' => $group->sum('vat_cents')]);
        // Une note partielle ne reprend pas les lignes de la facture : une seule ligne, et la TVA de ce qui est rendu.
        $partial = $note !== null && $note->total_cents < $invoice->total_cents;
        if ($partial) {
            $rates = $this->partialRates($rates, $note);
            $lines = collect([(object) [
                'label' => __('Remboursement partiel de la facture :number', ['number' => $invoice->number]), 'quantity' => 1,
                'unit_price_cents' => $note->total_cents, 'vat_rate' => $rates->count() === 1 ? $rates->keys()->first() : null,
                'net_cents' => $note->net_cents, 'vat_cents' => $note->vat_cents, 'total_cents' => $note->total_cents,
            ]]);
        }

        return view('pdf.invoice', [
            'seller' => config('invoicing.seller'),
            'invoice' => $invoice,
            'note' => $note,
            'partial' => $partial,
            'lines' => $lines,
            'payment' => $payment,
            // F15 : un paiement que l'avoir couvre en entier n'est pas « par carte ».
            'paidByCredit' => (int) StoreCreditUsage::where('payment_id', $payment->id)->sum('amount_cents') >= $payment->amount_cents,
            'rates' => $rates,
        ])->render();
    }

    /**
     * TVA d'une note partielle, par taux. Un seul taux sur la facture, ou un remboursement au taux du terrain seul
     * (déplacement moins cher) : tout est à ce taux. Sinon, chaque taux garde la proportion de la facture,
     * comme BookingService::refund ; le dernier prend le reste pour retomber au centime près sur la note.
     *
     * @param  Collection<string, array{net: int, vat: int}>  $rates
     * @return Collection<string, array{net: int, vat: int}>
     */
    private function partialRates(Collection $rates, CreditNote $note): Collection
    {
        foreach ($rates->keys() as $value) {
            if ($rates->count() === 1 || abs((int) round($note->net_cents * (float) $value / 100) - $note->vat_cents) <= 1) {
                return collect([$value => ['net' => $note->net_cents, 'vat' => $note->vat_cents]]);
            }
        }
        $left = ['net' => $note->net_cents, 'vat' => $note->vat_cents];
        $last = $rates->keys()->last();

        return $rates->map(function (array $amounts, string $value) use (&$left, $last, $rates, $note) {
            $part = $value === $last ? $left : [
                'net' => (int) round($amounts['net'] * $note->net_cents / max(1, $rates->sum('net'))),
                'vat' => (int) round($amounts['vat'] * $note->vat_cents / max(1, $rates->sum('vat'))),
            ];
            $left = ['net' => $left['net'] - $part['net'], 'vat' => $left['vat'] - $part['vat']];

            return $part;
        });
    }
}
