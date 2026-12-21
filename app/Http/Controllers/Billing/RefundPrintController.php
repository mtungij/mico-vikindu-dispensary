<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Reception\VisitTicketPrintController;
use App\Models\PaymentRefund;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Thermal slip for money handed back; the patient signs it to confirm they got it. */
class RefundPrintController extends Controller
{
    public function __invoke(Request $request, PaymentRefund $refund): View
    {
        abort_unless($refund->facility_id === currentFacility()?->id, 404);
        $paper = in_array($request->query('paper'), VisitTicketPrintController::PAPER_SIZES, true) ? $request->query('paper') : '80';

        return view('billing.print.refund', [
            'refund' => $refund->load(['invoice.patient', 'method', 'processedBy']),
            'facility' => currentFacility(),
            'paper' => $paper,
        ]);
    }
}
