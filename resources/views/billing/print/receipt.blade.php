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
        $numberOnly = $receipt->invoice?->visit?->daily_number !== null;
    @endphp
    <style>
        @page { size: {{ $paper }}mm auto; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; color: #000; }
        body { font-family: Arial, Helvetica, sans-serif; font-size: {{ $small ? '10px' : '12px' }}; }
        .receipt { width: {{ $width }}mm; margin: 0 auto; padding: 3mm 0 6mm; }
        .center { text-align: center; }
        .facility { font-size: {{ $small ? '11px' : '13px' }}; font-weight: 700; text-transform: uppercase; }
        .title { margin-top: 2mm; font-size: {{ $small ? '12px' : '14px' }}; font-weight: 800; letter-spacing: 1px; }
        .number { font-size: {{ $small ? '20px' : '26px' }}; font-weight: 800; margin: 1mm 0; }
        .rule { border-top: 1px dashed #000; margin: 2mm 0; }
        .row { display: flex; justify-content: space-between; gap: 2mm; padding: 0.4mm 0; }
        .row span:first-child { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .row span:last-child { text-align: right; font-weight: 700; white-space: nowrap; }
        .total { font-size: {{ $small ? '12px' : '14px' }}; }
        .note { margin-top: 1.5mm; font-weight: 700; text-align: center; }
        @media screen { body { background: #e5e7eb; padding: 16px 0; } .receipt { background: #fff; padding: 4mm; } }
    </style>
</head>
<body onload="window.print()">
<div class="receipt">
    <div class="center">
        <div class="facility">{{ $facility?->name }}</div>
        @if($facility?->phone_primary)<div>{{ $facility->phone_primary }}</div>@endif
        <div class="title">RISITI YA MALIPO</div>
        <div>{{ $receipt->receipt_number }}</div>
    </div>
    <div class="rule"></div>
    @if($numberOnly)
        <div class="center">Namba ya mgonjwa</div>
        <div class="center number">{{ $patient?->fullName() }}</div>
    @else
        <div class="row"><span>Patient</span><span>{{ $patient?->first_name }} {{ $patient?->last_name }}</span></div>
    @endif
    <div class="row"><span>Tarehe</span><span>{{ ($receipt->receipt_date ?? $receipt->created_at)?->format('d/m/Y H:i') }}</span></div>
    <div class="row"><span>Invoice</span><span>{{ $receipt->invoice?->invoice_number }}</span></div>
    @if($receipt->invoice?->visit)<div class="row"><span>Visit</span><span>{{ $receipt->invoice->visit->visit_number }}</span></div>@endif

    @if($paidItems->isNotEmpty())
        <div class="rule"></div>
        <div style="font-weight:700">Huduma zilizolipiwa</div>
        @foreach($paidItems as $line)
            <div class="row"><span>{{ $line['item']->description_snapshot ?? $line['item']->description }}@if((float) $line['item']->quantity > 1) x{{ rtrim(rtrim(number_format((float) $line['item']->quantity, 3, '.', ''), '0'), '.') }}@endif</span><span>{{ number_format($line['amount'], 2) }}</span></div>
        @endforeach
    @endif

    <div class="rule"></div>
    <div class="row total"><span>Paid now</span><span>TSh {{ number_format($receipt->amount, 2) }}</span></div>
    <div class="row"><span>Previous balance</span><span>{{ number_format($balanceBefore, 2) }}</span></div>
    <div class="row"><span>Remaining balance</span><span>{{ number_format($balanceAfter, 2) }}</span></div>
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
</body>
</html>
