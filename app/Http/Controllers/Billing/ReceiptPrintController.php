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
    /** Where the patient takes the receipt, by invoice item type. */
    private const NEXT_STEPS = [
        'laboratory_test' => 'Peleka risiti hii Maabara upimwe.',
        'medicine' => 'Peleka risiti hii Famasi uchukue dawa.',
        'procedure' => 'Peleka risiti hii kwa huduma ya procedure.',
    ];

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

        return view('billing.print.receipt', [
            'receipt' => $receipt,
            'facility' => currentFacility(),
            'paper' => $paper,
            'paidItems' => $paidItems,
            'nextSteps' => $paidItems->map(fn ($line) => self::NEXT_STEPS[$line['item']->item_type] ?? null)->filter()->unique()->values(),
        ]);
    }
}
