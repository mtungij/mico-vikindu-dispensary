<?php

namespace App\Services;

use App\Models\Department;
use App\Models\FacilitySetting;
use App\Models\Visit;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for whether a visit must pass through Triage
 * before reaching its destination department.
 */
class TriageRoutingService
{
    public function __construct(private readonly WorkflowModeService $modes) {}

    /**
     * Billing-only visits never pass through Triage. Otherwise RCH is
     * governed by the facility setting `rch.triage_required` (default on)
     * and every other department by its `requires_triage` flag.
     *
     * The visit's own mode snapshot wins; without a visit (e.g. a charge
     * preview before registration) the facility's current mode applies.
     */
    public function required(Department $destination, ?Visit $visit = null): bool
    {
        $billingOnly = $visit
            ? $this->modes->isBillingOnly($visit)
            : $this->modes->facilityIsBillingOnly($destination->facility_id);
        if ($billingOnly) {
            return false;
        }

        if ($destination->code === 'RCH') {
            return $this->rchTriageRequired($destination->facility_id);
        }

        return (bool) $destination->requires_triage;
    }

    public function rchTriageRequired(int $facilityId): bool
    {
        $value = FacilitySetting::query()
            ->where('facility_id', $facilityId)
            ->where('key', 'rch.triage_required')
            ->value('value');

        return $value === null || $value === '' ? true : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /**
     * The Triage department the visit should queue at, or null when the
     * patient should go straight to the destination.
     *
     * When Triage is required but its queue is disabled or inactive, other
     * departments fall back to the destination so the patient is never left
     * without a queue. RCH cannot start an encounter without Triage while
     * `rch.triage_required` is on, so that combination is rejected instead.
     */
    public function triageDepartment(Department $destination, ?Visit $visit = null): ?Department
    {
        if (! $this->required($destination, $visit)) {
            return null;
        }

        $triage = Department::query()
            ->where('facility_id', $destination->facility_id)
            ->where('code', 'TRI')
            ->where('queue_enabled', true)
            ->where('is_active', true)
            ->first();

        if (! $triage && $destination->code === 'RCH') {
            throw ValidationException::withMessages([
                'destination_department_id' => 'RCH inahitaji Triage, lakini foleni ya Triage haijawashwa. Washa foleni ya Triage au zima "RCH triage required".',
            ]);
        }

        return $triage;
    }
}
