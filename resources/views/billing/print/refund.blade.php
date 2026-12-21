<!doctype html>
<html lang="sw">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $refund->refund_number }}</title>
    @php
        $small = $paper === '58';
        $width = $small ? 48 : 72;
        $summary = $refund->itemSummary();
        $quantity = $summary['quantity'] !== null ? rtrim(rtrim(number_format($summary['quantity'], 3, '.', ''), '0'), '.') : null;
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
        .rule { border-top: 1px dashed #000; margin: 2mm 0; }
        .row { display: flex; justify-content: space-between; gap: 2mm; padding: 0.4mm 0; }
        .row span:first-child { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .row span:last-child { text-align: right; font-weight: 700; white-space: nowrap; }
        .total { font-size: {{ $small ? '12px' : '14px' }}; }
        .sign { margin-top: 8mm; border-top: 1px solid #000; padding-top: 1mm; text-align: center; }
        @media screen { body { background: #e5e7eb; padding: 16px 0; } .receipt { background: #fff; padding: 4mm; } }
    </style>
</head>
<body>
<script>
    window.addEventListener('afterprint', () => setTimeout(() => window.close(), 500));
    window.addEventListener('load', () => window.print());
</script>
<div class="receipt">
    <div class="center">
        <div class="facility">{{ $facility?->name }}</div>
        @if($facility?->phone_primary)<div>{{ $facility->phone_primary }}</div>@endif
        <div class="title">RISITI YA KURUDISHA PESA</div>
        <div>{{ $refund->refund_number }}</div>
    </div>
    <div class="rule"></div>
    <div class="row"><span>Tarehe</span><span>{{ $refund->processed_at?->format('d/m/Y H:i') }}</span></div>
    <div class="row"><span>Mgonjwa</span><span>{{ $refund->invoice?->patient?->fullName() }}</span></div>
    <div class="row"><span>Invoice</span><span>{{ $refund->invoice?->invoice_number }}</span></div>
    <div class="rule"></div>
    <div class="row"><span>{{ $summary['item'] ?? 'Huduma' }}{{ $quantity ? ' x'.$quantity : '' }}</span><span>{{ number_format((float) $refund->amount, 2) }}</span></div>
    <div class="row total"><span>Pesa iliyorudishwa</span><span>TSh {{ number_format((float) $refund->amount, 2) }}</span></div>
    <div class="row"><span>Method</span><span>{{ $refund->method?->name ?? '—' }}</span></div>
    <div class="row"><span>Sababu</span><span>{{ $refund->reason }}</span></div>
    <div class="row"><span>Imerudishwa na</span><span>{{ $refund->processedBy?->name }}</span></div>
    <div class="sign">Sahihi ya mgonjwa</div>
</div>
</body>
</html>
