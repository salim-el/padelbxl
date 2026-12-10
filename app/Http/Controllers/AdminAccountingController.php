<?php

namespace App\Http\Controllers;

use App\Models\CreditNote;
use App\Models\Invoice;
use App\Services\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** F33 : chaque mois, le gérant télécharge la liste des factures et des notes de crédit pour son comptable. */
class AdminAccountingController extends Controller
{
    public function export(Request $request): StreamedResponse
    {
        abort_unless($request->user()->can('manage-club'), 403);
        $input = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $month = CarbonImmutable::createFromFormat('!Y-m', $input['month'], Clock::ZONE);
        $from = $month->utc();
        $to = $month->addMonth()->utc();
        $invoices = Invoice::where('issued_at', '>=', $from)->where('issued_at', '<', $to)->orderBy('id')->get();
        $notes = CreditNote::with('invoice')->where('issued_at', '>=', $from)->where('issued_at', '<', $to)->orderBy('id')->get();
        activity('staff')->causedBy($request->user())->event('accounting-exported')
            ->withProperties(['month' => $input['month']])->log('Export comptable téléchargé');

        return response()->streamDownload(function () use ($invoices, $notes) {
            $out = fopen('php://output', 'w');
            // BOM et point-virgule : Excel en français ou en néerlandais ouvre le fichier tel quel.
            fwrite($out, "\u{FEFF}");
            fputcsv($out, ['Type', 'Numéro', 'Date', 'Client', 'Entreprise', 'N° TVA', 'Facture d’origine', 'HT', 'TVA', 'TTC'], ';');
            foreach ($invoices as $invoice) {
                fputcsv($out, self::row('Facture', $invoice->number, $invoice->issued_at, $invoice, null, [$invoice->net_cents, $invoice->vat_cents, $invoice->total_cents]), ';');
            }
            // Une note de crédit diminue le chiffre du mois : ses montants sont négatifs, la colonne s'additionne telle quelle.
            foreach ($notes as $note) {
                fputcsv($out, self::row('Note de crédit', $note->number, $note->issued_at, $note->invoice, $note->invoice->number, [-$note->net_cents, -$note->vat_cents, -$note->total_cents]), ';');
            }
            fclose($out);
        }, 'export-comptable-' . $input['month'] . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param  array{int, int, int}  $cents  HT, TVA et TTC en centimes */
    private static function row(string $type, string $number, CarbonImmutable $issuedAt, Invoice $invoice, ?string $origin, array $cents): array
    {
        // Un texte qui commence par = + - @ deviendrait une formule dans Excel : on le neutralise par une apostrophe.
        $text = array_map(
            fn (?string $v) => $v !== null && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v,
            [$number, $invoice->customer_name, $invoice->customer_company, $invoice->customer_vat, $origin]
        );

        return [$type, $text[0], Clock::local($issuedAt)->format('d/m/Y'), $text[1], $text[2], $text[3], $text[4],
            ...array_map(fn (int $c) => number_format($c / 100, 2, ',', ''), $cents)];
    }
}
