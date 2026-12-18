<?php

namespace App\Http\Controllers\Reception;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Visit;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Thermal-printer ticket the patient keeps; the doctor calls them by its number.
 */
class VisitTicketPrintController extends Controller
{
    public const PAPER_SIZES = ['80', '58'];

    public function __invoke(Request $request, Visit $visit): View
    {
        abort_unless($visit->facility_id === currentFacility()?->id && $request->user()->belongsToCurrentFacility(), 404);

        $paper = in_array($request->query('paper'), self::PAPER_SIZES, true) ? $request->query('paper') : '80';
        $visit->load(['patient', 'consultationService', 'destinationDepartment', 'invoice', 'currentQueue']);

        ActivityLog::query()->create([
            'user_id' => $request->user()->id,
            'event' => 'visit_ticket_printed',
            'subject_type' => Visit::class,
            'subject_id' => $visit->id,
            'new_values' => ['paper_mm' => (int) $paper, 'facility_id' => $visit->facility_id],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return view('reception.print.visit-ticket', [
            'visit' => $visit,
            'facility' => currentFacility(),
            'paper' => $paper,
            'paymentLabel' => self::paymentLabel($visit),
        ]);
    }

    /**
     * Payment line for the ticket, or null when nothing was charged so the
     * ticket shows no payment row at all (and never claims a payment).
     */
    public static function paymentLabel(Visit $visit): ?string
    {
        $invoice = $visit->invoice;
        $charged = (float) ($invoice?->patient_amount ?? 0);
        $balance = (float) ($invoice?->balance_amount ?? 0);

        return match (true) {
            $balance > 0 => 'Lipa TSh '.number_format($balance),
            $charged > 0 => 'Imelipwa',
            default => null,
        };
    }
}
