<?php

namespace App\Services;

use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Payment;
use App\Models\StoreCreditUsage;
use Barryvdh\DomPDF\Facade\Pdf;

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

        return view('pdf.invoice', [
            'seller' => config('invoicing.seller'),
            'invoice' => $invoice,
            'note' => $note,
            'lines' => $lines,
            'payment' => $payment,
            // F15 : un paiement que l'avoir couvre en entier n'est pas « par carte ».
            'paidByCredit' => (int) StoreCreditUsage::where('payment_id', $payment->id)->sum('amount_cents') >= $payment->amount_cents,
            // Une ligne de TVA par taux : 6 % pour le terrain, 21 % pour le matériel.
            'rates' => $lines->groupBy(fn (InvoiceLine $l) => (string) $l->vat_rate)
                ->map(fn ($group) => ['net' => $group->sum('net_cents'), 'vat' => $group->sum('vat_cents')]),
        ])->render();
    }
}
