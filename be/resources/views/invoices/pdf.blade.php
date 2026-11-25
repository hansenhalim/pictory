{{--
    A quotation or invoice as sent to the client, rendered by dompdf: an A4 sheet in the light
    editorial style of a moment's pages, Bodoni Moda for display and Manrope for text. dompdf has
    no flexbox or grid, so columns are tables.
--}}
@php
    use App\Models\Invoice;

    $title = $invoice->isQuotation() ? 'Quotation' : 'Invoice';
    $bank = config('invoices.payment');
    $contact = config('invoices.contact');
    $hours = $invoice->eventHours();
    $notes = $invoice->noteLines();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->number }}</title>
    <style>
        @font-face { font-family: 'Bodoni Moda'; font-weight: 400; font-style: normal; src: url('{{ $fontsPath }}/BodoniModa-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Bodoni Moda'; font-weight: 500; font-style: normal; src: url('{{ $fontsPath }}/BodoniModa-Medium.ttf') format('truetype'); }
        @font-face { font-family: 'Bodoni Moda'; font-weight: 400; font-style: italic; src: url('{{ $fontsPath }}/BodoniModa-Italic.ttf') format('truetype'); }
        @font-face { font-family: 'Manrope'; font-weight: 400; font-style: normal; src: url('{{ $fontsPath }}/Manrope-Regular.ttf') format('truetype'); }
        @font-face { font-family: 'Manrope'; font-weight: 600; font-style: normal; src: url('{{ $fontsPath }}/Manrope-SemiBold.ttf') format('truetype'); }
        @font-face { font-family: 'Manrope'; font-weight: 700; font-style: normal; src: url('{{ $fontsPath }}/Manrope-Bold.ttf') format('truetype'); }

        @page { margin: 20mm 20mm 44mm 20mm; }

        body, div, ul, li { margin: 0; padding: 0; }

        body {
            font-family: 'Manrope', sans-serif;
            font-size: 9.5pt;
            line-height: 1.35;
            color: #1c1b19;
        }

        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; padding: 0; }

        .display { font-family: 'Bodoni Moda', serif; font-weight: 400; }
        .muted { color: #77716a; }
        .accent { color: #4576bb; }
        .right { text-align: right; }

        .label {
            font-size: 7pt;
            font-weight: 600;
            letter-spacing: 1.6pt;
            text-transform: uppercase;
            color: #4576bb;
            margin-bottom: 5pt;
        }

        .masthead td { vertical-align: bottom; }
        .logo { width: 40mm; }
        .title { font-size: 36pt; line-height: 1; letter-spacing: 0.5pt; }
        .number { margin-top: 8pt; font-size: 8.5pt; letter-spacing: 0.6pt; }

        .rule { border-top: 0.6pt solid #1c1b19; margin: 9mm 0 7mm; }
        .hairline { border-top: 0.5pt solid #e2ddd5; }

        .party-name { font-size: 17pt; line-height: 1.2; }
        .party-line { margin-top: 2pt; }

        .lines { margin-top: 11mm; }
        .lines th {
            font-size: 7pt;
            font-weight: 600;
            letter-spacing: 1.6pt;
            text-transform: uppercase;
            color: #4576bb;
            text-align: left;
            padding: 0 0 6pt;
            border-bottom: 0.6pt solid #1c1b19;
        }
        .lines td { padding: 9pt 0; border-bottom: 0.5pt solid #e2ddd5; font-size: 10.5pt; }
        .lines .amount { width: 45mm; text-align: right; }

        .totals { width: 82mm; margin: 6mm 0 0 auto; }
        .totals td { padding: 3pt 0; }
        .totals .value { text-align: right; }
        .totals .grand td { padding-top: 8pt; padding-bottom: 6pt; border-top: 0.6pt solid #1c1b19; vertical-align: bottom; }
        .totals .grand .value { font-family: 'Bodoni Moda', serif; font-size: 17pt; line-height: 1.1; }

        .stamp {
            margin-right: 8pt;
            padding: 1pt 6pt;
            border: 0.6pt solid #4576bb;
            color: #4576bb;
            font-size: 7pt;
            font-weight: 700;
            letter-spacing: 1.6pt;
            text-transform: uppercase;
        }

        .notes { margin-top: 12mm; }
        .notes li { margin: 0 0 2pt 10pt; }
        .due { margin-top: 8mm; font-family: 'Bodoni Moda', serif; font-style: italic; font-size: 10.5pt; color: #4d4842; }

        footer { position: fixed; left: 0; right: 0; bottom: -34mm; }
        footer .info td { width: 50%; }
        footer .meta { margin-top: 5mm; padding-top: 3mm; font-size: 7.5pt; letter-spacing: 0.6pt; }
    </style>
</head>
<body>
    <footer>
        <table class="info">
            <tr>
                <td>
                    <div class="label">Payment</div>
                    <div>{{ $bank['account_name'] }}</div>
                    <div>{{ $bank['account_number'] }} ({{ $bank['bank'] }})</div>
                </td>
                <td class="right">
                    <div class="label">Contact</div>
                    <div>IG {{ $contact['instagram'] }}</div>
                    <div>WA {{ $contact['whatsapp'] }}</div>
                </td>
            </tr>
        </table>
        <table class="meta hairline muted">
            <tr>
                <td>{{ $contact['website'] }}</td>
                <td class="right">{{ $invoice->number }}</td>
            </tr>
        </table>
    </footer>

    <table class="masthead">
        <tr>
            <td><img class="logo" src="{{ $logo }}" alt="pictory photobooth"></td>
            <td class="right">
                <div class="display title">{{ $title }}</div>
                <div class="number">
                    @if ($invoice->status === 'paid')
                        <span class="stamp">Paid in full</span>
                    @elseif ($invoice->isCancelled())
                        <span class="stamp">Cancelled</span>
                    @endif
                    <strong>{{ $invoice->number }}</strong>
                    <span class="muted">&nbsp;·&nbsp; {{ $invoice->issuedOn()->format('j F Y') }}</span>
                </div>
            </td>
        </tr>
    </table>

    <div class="rule"></div>

    <table>
        <tr>
            <td style="width: 50%; padding-right: 8mm">
                <div class="label">{{ $invoice->isQuotation() ? 'Quotation for' : 'Billed to' }}</div>
                <div class="display party-name">{{ $invoice->client_name }}</div>
                @if ($invoice->client_subtitle)
                    <div class="party-line muted">{{ $invoice->client_subtitle }}</div>
                @endif
            </td>
            <td style="width: 50%">
                <div class="label">Event</div>
                <div class="display party-name">{{ $invoice->event_name }}</div>
                <div class="party-line">
                    {{ $invoice->event_date->format('j F Y') }}@if ($hours)<span class="muted">&nbsp;·&nbsp; Pk. {{ $hours }}</span>@endif
                </div>
                @if ($invoice->venue)
                    <div class="muted">{{ $invoice->venue }}</div>
                @endif
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th>Description</th>
                <th class="amount">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice->lines as $line)
                <tr>
                    <td>{{ $line->description }}</td>
                    <td class="amount">{{ number_format($line->amount, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        @if ($invoice->discount > 0)
            <tr>
                <td class="muted">Sub Total</td>
                <td class="value">{{ Invoice::formatRupiah($invoice->subtotal) }}</td>
            </tr>
            <tr>
                <td class="muted">{{ $invoice->discountLabel() }}</td>
                <td class="value muted">-{{ Invoice::formatRupiah($invoice->discount) }}</td>
            </tr>
        @endif
        <tr class="grand">
            <td><strong>Total</strong></td>
            <td class="value">{{ Invoice::formatRupiah($invoice->total) }}</td>
        </tr>
        @if (! $invoice->isQuotation() && $invoice->paid > 0)
            @foreach ($invoice->payments as $payment)
                <tr>
                    <td class="muted">Paid {{ $payment->paid_on->format('j M Y') }}</td>
                    <td class="value muted">-{{ Invoice::formatRupiah($payment->amount) }}</td>
                </tr>
            @endforeach
            <tr>
                <td><strong>Balance</strong></td>
                <td class="value"><strong>{{ Invoice::formatRupiah($invoice->balance) }}</strong></td>
            </tr>
        @endif
    </table>

    @if ($notes)
        <div class="notes">
            <div class="label">Notes</div>
            <ul>
                @foreach ($notes as $note)
                    <li>{{ $note }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if (! $invoice->isCancelled() && $invoice->status !== 'paid')
        <div class="due">Payment due before the event date ({{ $invoice->event_date->format('j F Y') }}).</div>
    @endif
</body>
</html>
