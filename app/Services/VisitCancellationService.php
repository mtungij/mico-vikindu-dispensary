<?php

namespace App\Services;

use App\Enums\ClinicalEncounterStatus;
use App\Enums\InvoiceStatus;
use App\Enums\VisitStatus;
use App\Models\Invoice;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin-only: cancel a visit that should not have been opened (registered twice,
 * or the patient left before being served). Nothing is deleted: the visit, its
 * queues and its unpaid bill are marked cancelled and the reason is kept.
 */
class VisitCancellationService
{
    public function __construct(private readonly WorkflowService $workflow) {}

    public function canCancel($user): bool
    {
        return $user !== null && $user->can('reception.cancel-visit') && $user->can('workflow.manage-settings');
    }

    public function cancel(Visit $visit, $actor, string $reason): Visit
    {
        abort_unless($this->canCancel($actor), 403);
        abort_unless($visit->facility_id === currentFacility()?->id, 403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['cancelReason' => 'Andika sababu ya kughairi ziara.']);
        }

        return DB::transaction(function () use ($visit, $actor, $reason): Visit {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            if (in_array($visit->visit_status, [VisitStatus::Completed, VisitStatus::Cancelled, VisitStatus::Referred, VisitStatus::Discharged], true)) {
                throw ValidationException::withMessages(['cancelReason' => 'Ziara hii imeshafungwa.']);
            }
            $invoices = Invoice::query()->where('visit_id', $visit->id)->whereNotIn('status', ['cancelled', 'void', 'voided'])->lockForUpdate()->get();
            if ($invoices->contains(fn (Invoice $invoice): bool => (float) $invoice->paid_amount > 0)) {
                throw ValidationException::withMessages(['cancelReason' => 'Ziara hii ina malipo yaliyopokelewa, haiwezi kughairiwa.']);
            }
            if ($visit->clinicalEncounters()->whereNotIn('status', [ClinicalEncounterStatus::Completed->value, ClinicalEncounterStatus::Cancelled->value, ClinicalEncounterStatus::Referred->value])->exists()) {
                throw ValidationException::withMessages(['cancelReason' => 'Daktari ameshaanza consultation ya ziara hii.']);
            }

            foreach ($invoices as $invoice) {
                $invoice->items()->update(['status' => 'cancelled']);
                $invoice->update([
                    'status' => 'cancelled',
                    'invoice_status' => InvoiceStatus::Cancelled,
                    'balance_amount' => 0,
                    'void_reason' => $reason,
                    'voided_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
            }

            return $this->workflow->cancelVisit($visit, $actor, $reason);
        });
    }
}
