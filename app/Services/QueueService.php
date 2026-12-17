<?php

namespace App\Services;

use App\Enums\VisitStatus;
use App\Models\Department;
use App\Models\PatientQueue;
use App\Models\Visit;

class QueueService
{
    public function __construct(private readonly QueueNumberService $numbers, private readonly WorkflowService $workflow) {}

    public function createQueue(Visit $visit, $actor): ?PatientQueue
    {
        $status = $visit->visit_status;
        $department = $visit->destinationDepartment;

        if ($status === VisitStatus::AwaitingTriage) {
            $triage = Department::query()
                ->where('facility_id', $visit->facility_id)
                ->where('code', 'TRI')
                ->where('queue_enabled', true)
                ->where('is_active', true)
                ->first();

            // Never strand a patient: with no usable Triage queue, go straight to the destination.
            if ($triage) {
                $department = $triage;
            } else {
                $status = VisitStatus::AwaitingDepartment;
            }
        }

        if (! $department || ! $department->queue_enabled) {
            return null;
        }

        return $this->workflow->createQueue($visit, $department, $actor, $status);
    }
}
