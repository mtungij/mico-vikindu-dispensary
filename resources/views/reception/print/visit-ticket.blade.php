<!doctype html>
<html lang="sw">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tiketi {{ $visit->patient?->fullName() }}</title>
    @php($width = $paper === '58' ? 48 : 72)
    <style>
        @page { size: {{ $paper }}mm auto; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; color: #000; }
        body { font-family: Arial, Helvetica, sans-serif; }
        .ticket { width: {{ $width }}mm; margin: 0 auto; padding: 3mm 0 6mm; text-align: center; }
        .facility { font-size: {{ $paper === '58' ? '11px' : '13px' }}; font-weight: 700; text-transform: uppercase; }
        .muted { font-size: {{ $paper === '58' ? '9px' : '10px' }}; }
        .label { margin-top: 3mm; font-size: {{ $paper === '58' ? '10px' : '12px' }}; }
        .number { margin: 1mm 0 2mm; font-size: {{ $paper === '58' ? '30px' : '40px' }}; font-weight: 800; letter-spacing: 1px; }
        .rule { border-top: 1px dashed #000; margin: 2mm 0; }
        .row { display: flex; justify-content: space-between; gap: 2mm; font-size: {{ $paper === '58' ? '10px' : '12px' }}; text-align: left; padding: 0.5mm 0; }
        .row span:last-child { text-align: right; font-weight: 700; }
        .note { margin-top: 3mm; font-size: {{ $paper === '58' ? '10px' : '12px' }}; font-weight: 700; }
        @media screen { body { background: #e5e7eb; padding: 16px 0; } .ticket { background: #fff; padding: 4mm; } }
    </style>
</head>
<body onload="window.print()">
    <div class="ticket">
        <div class="facility">{{ $facility?->name }}</div>
        @if($facility?->phone_primary)<div class="muted">{{ $facility->phone_primary }}</div>@endif
        <div class="rule"></div>
        @php($numberIsName = $visit->daily_number !== null && $visit->patient?->first_name === $visit->registered_at?->format('dm').'-'.str_pad((string) $visit->daily_number, 3, '0', STR_PAD_LEFT))
        <div class="label">{{ $numberIsName ? 'NAMBA YAKO' : 'MGONJWA' }}</div>
        <div class="number" style="{{ $numberIsName ? '' : 'font-size: '.($paper === '58' ? '20px' : '26px').'; overflow-wrap: anywhere;' }}">{{ $visit->patient?->fullName() }}</div>
        @if($visit->currentQueue?->queue_number)<div class="label">Namba ya foleni: <strong>{{ $visit->currentQueue->queue_number }}</strong></div>@endif
        <div class="rule"></div>
        <div class="row"><span>Huduma</span><span>{{ $visit->consultationService?->name ?? $visit->destinationDepartment?->name }}</span></div>
        <div class="row"><span>Tarehe</span><span>{{ $visit->registered_at?->format('d/m/Y H:i') }}</span></div>
        @if($paymentLabel)<div class="row"><span>Malipo</span><span>{{ $paymentLabel }}</span></div>@endif
        <div class="row"><span>Visit</span><span>{{ $visit->visit_number }}</span></div>
        <div class="rule"></div>
        <div class="note">Tunza tiketi hii. Utaitwa kwa jina au namba ya foleni.</div>
    </div>
</body>
</html>
