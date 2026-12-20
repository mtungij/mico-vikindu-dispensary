<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Reception\VisitTicketPrintController;
use App\Models\Receipt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Thermal receipt listing what the payment covered. The patient carries it to
 * the laboratory or pharmacy as proof that the service was paid for.
 */
class ReceiptPrintController extends Controller
{
    /**
     * Departments that keep their own slip, by invoice item type:
     * [section name, slip title, note on the patient copy, note on the slip].
     */
    public const SECTIONS = [
        'laboratory_test' => ['Maabara', 'RISITI YA MAABARA', 'Peleka risiti hii Maabara upimwe.', 'Kipande hiki kibaki Maabara.'],
        'procedure' => ['Procedure', 'RISITI YA PROCEDURE', 'Peleka risiti hii kwa huduma ya procedure.', 'Kipande hiki kibaki kwa mtoa huduma ya procedure.'],
        'medicine' => ['Famasi (Dawa)', 'RISITI YA FAMASI', 'Peleka risiti hii Famasi uchukue dawa.', 'Kipande hiki kibaki Famasi.'],
    ];

    public const MAX_PATIENT_RECEIPTS = 200;

    public function __invoke(Request $request, Receipt $receipt): View
    {
        Gate::authorize('print', $receipt);

        $paper = in_array($request->query('paper'), VisitTicketPrintController::PAPER_SIZES, true) ? $request->query('paper') : '80';
        $receipt->load(['invoice.patient', 'invoice.visit', 'payment.method', 'payment.allocations.invoiceItem']);
        $paidItems = ($receipt->payment?->allocations ?? collect())
            ->filter(fn ($allocation) => $allocation->reversed_at === null && (float) $allocation->allocated_amount > 0)
            ->groupBy('invoice_item_id')
            ->map(fn ($allocations) => [
                'item' => $allocations->first()->invoiceItem,
                'amount' => (float) $allocations->sum('allocated_amount'),
            ])
            ->filter(fn ($line) => $line['item'] !== null)
            ->values();

        // Patient copy lists every paid line grouped by department; each department
        // with its own slip gets a separate tear-off page it can keep.
        $sections = $paidItems
            ->groupBy(fn ($line) => array_key_exists($line['item']->item_type, self::SECTIONS) ? $line['item']->item_type : 'other')
            ->sortBy(fn ($lines, $type) => array_search($type, [...array_keys(self::SECTIONS), 'other'], true))
            ->map(fn ($lines, $type) => [
                'type' => $type,
                'name' => self::SECTIONS[$type][0] ?? 'Huduma nyingine',
                'slip_title' => self::SECTIONS[$type][1] ?? null,
                'note' => self::SECTIONS[$type][2] ?? null,
                'slip_note' => self::SECTIONS[$type][3] ?? null,
                'lines' => $lines->values(),
                'total' => (float) $lines->sum('amount'),
            ])
            ->values();
        $split = $request->query('split', '1') !== '0';
        // Several patients paid at once (e.g. twelve for kubembea): each gets a receipt
        // for one unit of the service instead of sharing the combined one.
        $perPatient = $paidItems->flatMap(function (array $line) {
            $units = max(1, (int) round((float) $line['item']->quantity));

            return array_fill(0, min($units, self::MAX_PATIENT_RECEIPTS), ['item' => $line['item'], 'amount' => $line['amount'] / $units]);
        })->take(self::MAX_PATIENT_RECEIPTS)->values();
        $each = $request->query('each') === '1' && $perPatient->count() > 1;

        return view('billing.print.receipt', [
            'receipt' => $receipt,
            'facility' => currentFacility(),
            'paper' => $paper,
            'sections' => $sections,
            'slips' => $split && ! $each ? $sections->filter(fn ($section) => $section['slip_title'] !== null)->values() : collect(),
            'nextSteps' => $sections->pluck('note')->filter()->values(),
            'patientReceipts' => $each ? $perPatient : collect(),
        ]);
    }
}
