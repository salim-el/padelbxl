@php
    // Montants en euros, à la belge : 1 234,56 €.
    $eur = fn (int $cents) => number_format($cents / 100, 2, ',', ' ').' €';
    $date = fn ($at) => \App\Services\Clock::local($at)->format('d/m/Y');
    $rate = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, ',', ''), '0'), ',').' %';
    $doc = $note ?? $invoice;
    $methods = ['card' => __('carte'), 'cash' => __('espèces'), 'terminal' => __('terminal de paiement')];
    $title = $note ? __('Note de crédit') : __('Facture');
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} {{ $doc->number }}</title>
    {{-- Document rendu par Dompdf, jamais servi comme page : la CSP du site ne s'y applique pas, et il n'y a aucun script. --}}
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #0E1B2C; }
        h1 { font-size: 18pt; margin: 0 0 4pt; }
        table { width: 100%; border-collapse: collapse; }
        .parties td { vertical-align: top; width: 50%; padding: 0 0 18pt; }
        .lines th { text-align: left; border-bottom: 1pt solid #0E1B2C; padding: 4pt; font-size: 9pt; }
        .lines td { border-bottom: 0.5pt solid #DAD7CC; padding: 4pt; }
        .num { text-align: right; }
        .totals { width: 45%; margin-left: 55%; margin-top: 12pt; }
        .totals td { padding: 3pt 4pt; }
        .grand td { border-top: 1pt solid #0E1B2C; font-weight: bold; }
        .muted { color: #5F6B78; font-size: 9pt; }
    </style>
</head>
<body>
    <table class="parties">
        <tr>
            <td>
                <strong>{{ $seller['name'] }}</strong><br>
                {{ $seller['street'] }}<br>
                {{ $seller['postcode'] }} {{ $seller['city'] }}
                @if (! empty($seller['vat']))
                    <br>{{ __('TVA :vat', ['vat' => $seller['vat']]) }}
                @endif
                @if (! empty($seller['email']))
                    <br>{{ $seller['email'] }}
                @endif
            </td>
            <td>
                <h1>{{ $title }}</h1>
                {{ __('N° :number', ['number' => $doc->number]) }}<br>
                {{ __('Date : :date', ['date' => $date($doc->issued_at)]) }}
                @if ($note)
                    <br>{{ __('Se rapporte à la facture :number du :date', ['number' => $invoice->number, 'date' => $date($invoice->issued_at)]) }}
                @endif
            </td>
        </tr>
        <tr>
            <td colspan="2">
                <span class="muted">{{ __('Client') }}</span><br>
                @if ($invoice->customer_company)
                    <strong>{{ $invoice->customer_company }}</strong><br>
                    {{ $invoice->customer_name }}<br>
                    {{ __('TVA :vat', ['vat' => $invoice->customer_vat]) }}
                    @if ($invoice->customer_address)
                        <br>{{ $invoice->customer_address }}
                    @endif
                @else
                    <strong>{{ $invoice->customer_name }}</strong>
                @endif
            </td>
        </tr>
    </table>

    @if ($note)
        <p>{{ __('Motif : :reason', ['reason' => $note->reason]) }}</p>
    @endif

    <table class="lines">
        <thead>
            <tr>
                <th>{{ __('Description') }}</th>
                <th class="num">{{ __('Quantité') }}</th>
                <th class="num">{{ __('Prix unitaire TTC') }}</th>
                <th class="num">{{ __('TVA') }}</th>
                <th class="num">{{ __('Hors TVA') }}</th>
                <th class="num">{{ __('Montant TVA') }}</th>
                <th class="num">{{ __('TTC') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ $line->label }}</td>
                    <td class="num">{{ $line->quantity }}</td>
                    <td class="num">{{ $eur($line->unit_price_cents) }}</td>
                    <td class="num">{{ $line->vat_rate === null ? '—' : $rate($line->vat_rate) }}</td>
                    <td class="num">{{ $eur($line->net_cents) }}</td>
                    <td class="num">{{ $eur($line->vat_cents) }}</td>
                    <td class="num">{{ $eur($line->total_cents) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        @foreach ($rates as $value => $amounts)
            <tr>
                <td>{{ __('TVA :rate sur :net', ['rate' => $rate($value), 'net' => $eur($amounts['net'])]) }}</td>
                <td class="num">{{ $eur($amounts['vat']) }}</td>
            </tr>
        @endforeach
        <tr>
            <td>{{ __('Total hors TVA') }}</td>
            <td class="num">{{ $eur($doc->net_cents) }}</td>
        </tr>
        <tr>
            <td>{{ __('Total TVA') }}</td>
            <td class="num">{{ $eur($doc->vat_cents) }}</td>
        </tr>
        <tr class="grand">
            <td>{{ $note ? __('Total remboursé TTC') : __('Total TTC') }}</td>
            <td class="num">{{ $eur($doc->total_cents) }}</td>
        </tr>
    </table>

    <p class="muted">
        @if ($partial)
            {{ __('Montant remboursé au client. Cette note de crédit rectifie en partie la facture :number.', ['number' => $invoice->number]) }}
        @elseif ($note)
            {{ __('Montant remboursé au client. Cette note de crédit annule la facture :number.', ['number' => $invoice->number]) }}
        @else
            {{ __('Payée le :date par :method. Reste à payer : :rest.', ['date' => $date($payment->paid_at), 'method' => $paidByCredit ? __('avoir') : ($methods[$payment->method] ?? $payment->method), 'rest' => $eur(0)]) }}
        @endif
    </p>
</body>
</html>
