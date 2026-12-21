<!doctype html>
<html lang="sw">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $receipt->receipt_number }}</title>
    @php
        $small = $paper === '58';
        $width = $small ? 48 : 72;
        $paymentsThroughReceipt = $receipt->invoice?->payments()->where('status', 'confirmed')->where('id', '<=', $receipt->payment_id)->sum('amount') ?? 0;
        $previouslyPaid = max(0, (float) $paymentsThroughReceipt - (float) $receipt->amount);
        $balanceBefore = (float) ($receipt->payment?->metadata['invoice_balance_before'] ?? max(0, (float) ($receipt->invoice?->patient_amount ?? 0) - $previouslyPaid - (float) ($receipt->invoice?->waiver_amount ?? 0)));
        $balanceAfter = (float) ($receipt->payment?->metadata['invoice_balance_after'] ?? max(0, $balanceBefore - (float) $receipt->amount));
        $patient = $receipt->invoice?->patient;
        $patientName = trim((string) $patient?->fullName());
        $numberOnly = $receipt->invoice?->visit?->daily_number !== null;
        // Early number-only registrations stored "ddmm-NNN" as the name.
        $patientLabel = preg_match('/^\d{4}-\d{3}$/', $patientName) ? 'Namba ya mgonjwa' : 'Mgonjwa';
        $paidAt = ($receipt->receipt_date ?? $receipt->created_at)?->format('d/m/Y H:i');
        $money = fn ($amount) => number_format((float) $amount, 2);
        $quantity = fn ($item) => (float) $item->quantity > 1 ? ' x'.rtrim(rtrim(number_format((float) $item->quantity, 3, '.', ''), '0'), '.') : '';
        $grouped = $sections->count() > 1;
    @endphp
    <style>
        @page { size: {{ $paper }}mm auto; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; color: #000; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: {{ $small ? '10px' : '12px' }}; }
        .receipt { width: {{ $width }}mm; margin: 0 auto; padding: 3mm 0 6mm; }
        .slip { break-before: page; page-break-before: always; }
        .center { text-align: center; }
        .facility { font-size: {{ $small ? '11px' : '13px' }}; font-weight: 700; text-transform: uppercase; }
        .title { margin-top: 2mm; font-size: {{ $small ? '12px' : '14px' }}; font-weight: 800; letter-spacing: 1px; }
        .number { font-size: {{ $small ? '18px' : '24px' }}; font-weight: 800; margin: 1mm 0; overflow-wrap: anywhere; }
        .rule { border-top: 1px dashed #000; margin: 2mm 0; }
        .row { display: flex; justify-content: space-between; gap: 2mm; padding: 0.4mm 0; }
        .row span:first-child { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .row span:last-child { text-align: right; font-weight: 700; white-space: nowrap; }
        .section { margin-top: 1.5mm; font-weight: 700; text-transform: uppercase; }
        .subtotal { border-top: 1px dotted #000; margin-top: 0.5mm; }
        .total { font-size: {{ $small ? '12px' : '14px' }}; }
        .paid { margin: 2mm auto 0; width: fit-content; border: 2px solid #000; padding: 0.5mm 3mm; font-weight: 800; letter-spacing: 2px; }
        .note { margin-top: 1.5mm; font-weight: 700; text-align: center; }
        .cut { display: none; }
        @media screen {
            body { background: #e5e7eb; padding: 16px 0; }
            .receipt { background: #fff; padding: 4mm; }
            .cut { display: block; width: {{ $width }}mm; margin: 3mm auto; text-align: center; color: #6b7280; font-size: 11px; }
        }
    </style>
</head>
<body>
<script>
    // Print on open, then close this receipt window. Firefox ignores close() while the
    // print job still holds the page, so wait a moment after the print dialog ends.
    window.addEventListener('afterprint', () => setTimeout(() => window.close(), 500));
    window.addEventListener('load', () => window.print());
</script>
@if($patientReceipts->isEmpty())
{{-- Patient copy --}}
<div class="receipt">
    <div class="center">
        <div class="facility">{{ $facility?->name }}</div>
        @if($facility?->phone_primary)<div>{{ $facility->phone_primary }}</div>@endif
        <div class="title">RISITI YA MALIPO</div>
        <div>{{ $receipt->receipt_number }}</div>
    </div>
    <div class="rule"></div>
    @if($numberOnly)
        <div class="center">{{ $patientLabel }}</div>
        <div class="center number">{{ $patientName }}</div>
    @else
        <div class="row"><span>Patient</span><span>{{ $patient?->first_name }} {{ $patient?->last_name }}</span></div>
    @endif
    <div class="row"><span>Tarehe</span><span>{{ $paidAt }}</span></div>
    <div class="row"><span>Invoice</span><span>{{ $receipt->invoice?->invoice_number }}</span></div>
    @if($receipt->invoice?->visit)<div class="row"><span>Visit</span><span>{{ $receipt->invoice->visit->visit_number }}</span></div>@endif

    @if($sections->isNotEmpty())
        <div class="rule"></div>
        <div style="font-weight:700">Huduma zilizolipiwa</div>
        @foreach($sections as $section)
            @if($grouped)<div class="section">{{ $section['name'] }}</div>@endif
            @foreach($section['lines'] as $line)
                <div class="row"><span>{{ $line['item']->description_snapshot ?? $line['item']->description }}{{ $quantity($line['item']) }}</span><span>{{ $money($line['amount']) }}</span></div>
            @endforeach
            @if($grouped)<div class="row subtotal"><span>Jumla {{ $section['name'] }}</span><span>{{ $money($section['total']) }}</span></div>@endif
        @endforeach
    @endif

    <div class="rule"></div>
    <div class="row total"><span>Paid now</span><span>TSh {{ $money($receipt->amount) }}</span></div>
    <div class="row"><span>Previous balance</span><span>{{ $money($balanceBefore) }}</span></div>
    <div class="row"><span>Remaining balance</span><span>{{ $money($balanceAfter) }}</span></div>
    <div class="row"><span>Method</span><span>{{ $receipt->payment_method_snapshot }}</span></div>
    @if($receipt->transaction_reference_snapshot)<div class="row"><span>Reference</span><span>{{ $receipt->transaction_reference_snapshot }}</span></div>@endif
    <div class="row"><span>Received By</span><span>{{ $receipt->cashier_name_snapshot }}</span></div>

    @if($nextSteps->isNotEmpty())
        <div class="rule"></div>
        @foreach($nextSteps as $step)<div class="note">{{ $step }}</div>@endforeach
    @endif
    <div class="rule"></div>
    <div class="center">Asante kwa kutuhudumia.</div>
</div>

{{-- One tear-off slip per department, each on its own page so the printer cuts between them. --}}
@foreach($slips as $slip)
    <div class="cut">✂ - - - - - - - - - - - - - - - - - -</div>
    <div class="receipt slip">
        <div class="center">
            <div class="facility">{{ $facility?->name }}</div>
            <div class="title">{{ $slip['slip_title'] }}</div>
            <div>{{ $receipt->receipt_number }}</div>
        </div>
        <div class="rule"></div>
        <div class="center">{{ $patientLabel }}</div>
        <div class="center number">{{ $patientName }}</div>
        <div class="row"><span>Tarehe</span><span>{{ $paidAt }}</span></div>
        @if($receipt->invoice?->visit)<div class="row"><span>Visit</span><span>{{ $receipt->invoice->visit->visit_number }}</span></div>@endif
        <div class="rule"></div>
        @foreach($slip['lines'] as $line)
            <div class="row"><span>{{ $line['item']->description_snapshot ?? $line['item']->description }}{{ $quantity($line['item']) }}</span><span>{{ $money($line['amount']) }}</span></div>
        @endforeach
        <div class="row total subtotal"><span>Jumla</span><span>TSh {{ $money($slip['total']) }}</span></div>
        <div class="paid">IMELIPWA</div>
        <div class="rule"></div>
        <div class="note">{{ $slip['slip_note'] }}</div>
        <div class="center" style="margin-top:1mm">Cashier: {{ $receipt->cashier_name_snapshot }}</div>
    </div>
@endforeach

@endif

{{-- Several clients paid at once: each gets a receipt naming only the service and its price. --}}
@foreach($patientReceipts as $index => $line)
    @if(! $loop->first)<div class="cut">✂ - - - - - - - - - - - - - - - - - -</div>@endif
    <div @class(['receipt', 'slip' => ! $loop->first])>
        <div class="center">
            <div class="facility">{{ $facility?->name }}</div>
            @if($facility?->phone_primary)<div>{{ $facility->phone_primary }}</div>@endif
            <div class="title">RISITI YA MALIPO</div>
            <div>{{ $receipt->receipt_number }}</div>
        </div>
        <div class="row"><span>Tarehe</span><span>{{ $paidAt }}</span></div>
        <div class="rule"></div>
        <div class="row"><span>{{ $line['item']->description_snapshot ?? $line['item']->description }}</span><span>{{ $money($line['amount']) }}</span></div>
        <div class="row total subtotal"><span>Jumla</span><span>TSh {{ $money($line['amount']) }}</span></div>
        <div class="row"><span>Method</span><span>{{ $receipt->payment_method_snapshot }}</span></div>
        <div class="row"><span>Received By</span><span>{{ $receipt->cashier_name_snapshot }}</span></div>
        <div class="paid">IMELIPWA</div>
        <div class="rule"></div>
        <div class="center">Asante kwa kutuhudumia.</div>
    </div>
@endforeach
</body>
</html>
