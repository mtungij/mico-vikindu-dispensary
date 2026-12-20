<?php

namespace App\Services;

use App\Enums\PayerType;
use App\Models\ActivityLog;
use App\Models\Facility;
use App\Models\Service;
use App\Models\Visit;
use App\Models\WorkflowSetting;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Billing-only facilities can let reception charge some procedures directly
 * (e.g. dressing): the patient pays at the desk and never queues for OPD.
 * The administrator chooses which procedures appear at reception.
 */
class ReceptionDirectProcedureService
{
    public const SETTING_KEY = 'reception_direct_procedure_ids';

    public function __construct(
        private readonly WorkflowModeService $modes,
        private readonly ServicePricingService $pricing,
    ) {}

    /** @return list<int> */
    public function enabledIds(Facility|int|null $facility): array
    {
        $facilityId = $facility instanceof Facility ? $facility->id : $facility;
        if (! $facilityId) {
            return [];
        }
        $value = WorkflowSetting::query()->where('facility_id', $facilityId)->where('key', self::SETTING_KEY)->value('value');

        return collect(is_array($value) ? $value : [])->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
    }

    /** Every active procedure of the facility, the ones reception can charge directly first. */
    public function procedures(Facility $facility): Collection
    {
        $enabled = $this->enabledIds($facility);

        return Service::query()->where('facility_id', $facility->id)->where('is_active', true)
            ->where('service_type', 'procedure')->orderBy('name')->get()
            ->map(fn (Service $service) => $this->withPrice($service)->setAttribute('reception_direct', in_array($service->id, $enabled, true)))
            ->sortBy(fn (Service $service) => $service->reception_direct ? 0 : 1)->values();
    }

    /** The procedures reception may charge directly: only in billing-only mode and only with a cash price. */
    public function available(Facility|int|null $facility): Collection
    {
        $facilityId = $facility instanceof Facility ? $facility->id : $facility;
        if (! $facilityId || ! $this->modes->facilityIsBillingOnly($facilityId)) {
            return collect();
        }
        $ids = $this->enabledIds($facilityId);
        if ($ids === []) {
            return collect();
        }

        return Service::query()->where('facility_id', $facilityId)->where('is_active', true)
            ->where('service_type', 'procedure')->whereIn('id', $ids)->orderBy('name')->get()
            ->map(fn (Service $service) => $this->withPrice($service))
            ->filter(fn (Service $service) => $service->cash_price !== null && $service->cash_price > 0)->values();
    }

    /** @param  list<int|string>  $serviceIds */
    public function save(Facility $facility, array $serviceIds, $actor): array
    {
        $ids = Service::query()->where('facility_id', $facility->id)->where('service_type', 'procedure')
            ->whereIn('id', collect($serviceIds)->map(fn ($id) => (int) $id)->all())->orderBy('id')->pluck('id')->all();
        $previous = $this->enabledIds($facility);
        WorkflowSetting::query()->updateOrCreate(
            ['facility_id' => $facility->id, 'key' => self::SETTING_KEY],
            ['value' => $ids, 'type' => 'array', 'group' => 'workflow', 'updated_by' => $actor->id],
        );
        ActivityLog::query()->create([
            'user_id' => $actor->id,
            'event' => 'reception_direct_procedures_updated',
            'subject_type' => Facility::class,
            'subject_id' => $facility->id,
            'old_values' => ['service_ids' => $previous],
            'new_values' => ['service_ids' => $ids],
        ]);

        return $ids;
    }

    /**
     * The services for a reception charge, checked against what reception may sell.
     *
     * @param  list<int|string>  $serviceIds
     */
    public function resolveSelection(Facility|int $facility, array $serviceIds): Collection
    {
        $requested = collect($serviceIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        $services = $this->available($facility)->whereIn('id', $requested->all())->values();
        if ($requested->isEmpty() || $services->count() !== $requested->count()) {
            throw ValidationException::withMessages(['quickProcedureIds' => 'Procedure uliyochagua haipatikani Reception. Muulize msimamizi aiwashe kwenye Workflow Settings.']);
        }

        return $services;
    }

    /** A billing-only visit opened at reception for procedures only: it goes to the cashier, never to OPD. */
    public function isDirectVisit(?Visit $visit): bool
    {
        return $visit !== null
            && $this->modes->isBillingOnly($visit)
            && $visit->destinationDepartment()->value('code') === 'BIL';
    }

    private function withPrice(Service $service): Service
    {
        try {
            $price = (float) $this->pricing->resolvePriceForPatient($service, PayerType::Cash, null, null);
        } catch (\Throwable) {
            $price = null;
        }

        return $service->setAttribute('cash_price', $price);
    }
}
