<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\BillingCollectionReport as Report;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Downloads the billing collections report exactly as filtered on screen. */
class CollectionReportExportController extends Controller
{
    private const MAX_ROWS = 10000;

    public function __invoke(Request $request, string $format): Response
    {
        Gate::authorize('billing.view-dashboard');
        abort_unless(in_array($format, ['csv', 'pdf'], true), 404);

        $filters = Report::normalize($request->only(['period', 'from', 'to', 'category', 'method', 'cashier', 'search']));
        $lines = Report::hydrate(Report::lineQuery($filters)->limit(self::MAX_ROWS)->get());
        [$start] = Report::range($filters);
        $filename = 'ripoti-'.Str::slug($filters['category'] !== '' ? Report::CATEGORIES[$filters['category']] : 'makusanyo').'-'.$start->format('Ymd');

        return $format === 'csv'
            ? $this->csv($filters, $lines, $filename)
            : $this->pdf($filters, $lines, $filename, $request->boolean('inline'));
    }

    private function csv(array $filters, $lines, string $filename): Response
    {
        $rows = collect([
            [Report::title($filters)],
            ['Njia ya malipo', Report::methodName($filters) ?? 'Zote'],
            [],
            ['Tarehe', 'Risiti', 'Namba ya mgonjwa', 'Mgonjwa', 'Aina', 'Huduma', 'Idadi', 'Njia ya malipo', 'Cashier', 'Kiasi (TSh)'],
        ])->merge($lines->map(fn ($line) => [
            Carbon::parse($line->payment_date)->format('Y-m-d H:i'),
            $line->receipt_number ?? $line->payment_number,
            $line->patient_number,
            $line->patient_name,
            $line->category_label,
            $line->service_name,
            (float) $line->quantity,
            $line->method_name,
            $line->cashier_name,
            number_format((float) $line->amount, 2, '.', ''),
        ]))->push([])->push(['Jumla', '', '', '', '', '', '', '', '', number_format((float) $lines->sum('amount'), 2, '.', '')]);

        $csv = $rows->map(fn ($row) => collect($row)->map(fn ($value) => '"'.str_replace('"', '""', (string) $value).'"')->implode(','))->implode("\r\n");

        // BOM so Excel opens Swahili text and TSh amounts correctly.
        return response("\u{FEFF}".$csv."\r\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.csv"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function pdf(array $filters, $lines, string $filename, bool $inline = false): Response
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->loadHtml(view('billing.print.collection-report', [
            'facility' => currentFacility(),
            'filters' => $filters,
            'title' => Report::title($filters),
            'methodName' => Report::methodName($filters),
            'summary' => Report::summary($filters),
            'services' => Report::byService($filters),
            'lines' => $lines,
            'printedBy' => auth()->user()?->name,
        ])->render());
        $dompdf->render();
        $dompdf->getCanvas()->page_text(500, 810, 'Ukurasa {PAGE_NUM} / {PAGE_COUNT}', $dompdf->getFontMetrics()->getFont('Helvetica'), 8, [0.39, 0.45, 0.55]);

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            // inline opens the PDF in the browser for printing; otherwise it downloads.
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$filename.'.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
