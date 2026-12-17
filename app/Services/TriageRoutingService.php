<?php

namespace App\Services;

use App\Models\Department;
use App\Models\FacilitySetting;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for whether a visit must pass through Triage
 * before reaching its destination department.
 */
class TriageRoutingService
{
    /**
     * RCH is governed by the facility setting `rch.triage_required`
     * (default on); every other department by its `requires_triage` flag.
     */
    public function required(Department $destination): bool
    {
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
    public function triageDepartment(Department $destination): ?Department
    {
        if (! $this->required($destination)) {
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
