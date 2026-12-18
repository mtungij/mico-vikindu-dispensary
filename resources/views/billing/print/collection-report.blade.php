<!doctype html>
<html lang="sw">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @php
        $categories = \App\Services\BillingCollectionReport::CATEGORIES;
        $allTypes = $filters['category'] === '';
        $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.');
    @endphp
    <style>
        @page { margin: 14mm 12mm 16mm; }
        body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 9px; color: #0f172a; }
        h1 { font-size: 15px; margin: 0; }
        h2 { font-size: 11px; margin: 14px 0 6px; }
        .muted { color: #64748b; }
        .header { border-bottom: 2px solid #0f766e; padding-bottom: 6px; margin-bottom: 8px; }
        .facility { font-size: 12px; font-weight: bold; text-transform: uppercase; color: #0f766e; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 8px; text-transform: uppercase; color: #475569; border-bottom: 1px solid #cbd5e1; padding: 4px 4px; }
        td { padding: 3px 4px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
        .right { text-align: right; }
        .total td { border-top: 1.5px solid #334155; border-bottom: none; font-weight: bold; }
        .cards td { border: 1px solid #e2e8f0; padding: 6px; width: 25%; }
        .cards .value { font-size: 13px; font-weight: bold; }
    </style>
</head>
<body>
    <div class="header">
        <div class="facility">{{ $facility?->name }}</div>
        <h1>{{ $title }}</h1>
        <div class="muted">Njia ya malipo: {{ $methodName ?? 'Zote' }} · Imetolewa {{ now()->format('d/m/Y H:i') }}{{ $printedBy ? ' na '.$printedBy : '' }}</div>
    </div>

    <table class="cards">
        <tr>
            <td><div class="muted">Jumla iliyokusanywa</div><div class="value">TSh {{ number_format($summary['amount']) }}</div></td>
            <td><div class="muted">Huduma zilizolipiwa</div><div class="value">{{ number_format($summary['lines']) }}</div></td>
            <td><div class="muted">Malipo</div><div class="value">{{ number_format($summary['payments']) }}</div></td>
            <td><div class="muted">Wagonjwa</div><div class="value">{{ number_format($summary['patients']) }}</div></td>
        </tr>
    </table>

    <h2>Muhtasari kwa huduma</h2>
    <table>
        <thead><tr><th>Huduma</th>@if($allTypes)<th>Aina</th>@endif<th class="right">Mara</th><th class="right">Idadi</th><th class="right">Kiasi (TSh)</th></tr></thead>
        <tbody>
            @forelse($services as $row)
                <tr><td>{{ $row->name }}</td>@if($allTypes)<td>{{ $categories[$row->item_type] ?? $row->item_type }}</td>@endif<td class="right">{{ number_format((int) $row->times) }}</td><td class="right">{{ $qty($row->quantity) }}</td><td class="right">{{ number_format((float) $row->amount, 2) }}</td></tr>
            @empty
                <tr><td colspan="5" class="muted">Hakuna malipo kwa vigezo hivi.</td></tr>
            @endforelse
            <tr class="total"><td colspan="{{ $allTypes ? 4 : 3 }}">Jumla</td><td class="right">{{ number_format($summary['amount'], 2) }}</td></tr>
        </tbody>
    </table>

    <h2>Malipo yote ({{ number_format($lines->count()) }})</h2>
    <table>
        <thead><tr><th>Tarehe</th><th>Risiti</th><th>Mgonjwa</th><th>Huduma</th><th class="right">Idadi</th><th>Njia</th><th>Cashier</th><th class="right">Kiasi (TSh)</th></tr></thead>
        <tbody>
            @foreach($lines as $line)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($line->payment_date)->format('d/m/Y H:i') }}</td>
                    <td>{{ $line->receipt_number ?? $line->payment_number }}</td>
                    <td>{{ $line->patient_name }}</td>
                    <td>{{ $line->service_name }}@if($allTypes)<br><span class="muted">{{ $line->category_label }}</span>@endif</td>
                    <td class="right">{{ $qty($line->quantity) }}</td>
                    <td>{{ $line->method_name }}</td>
                    <td>{{ $line->cashier_name }}</td>
                    <td class="right">{{ number_format((float) $line->amount, 2) }}</td>
                </tr>
            @endforeach
            <tr class="total"><td colspan="7">Jumla</td><td class="right">{{ number_format((float) $lines->sum('amount'), 2) }}</td></tr>
        </tbody>
    </table>
</body>
</html>
