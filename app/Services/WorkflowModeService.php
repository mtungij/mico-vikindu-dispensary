<?php

namespace App\Services;

use App\Enums\WorkflowMode;
use App\Models\ActivityLog;
use App\Models\Facility;
use App\Models\FacilitySetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Single source of truth for the facility workflow mode.
 *
 * The facility setting decides the mode for new visits; each visit keeps a
 * snapshot (visits.workflow_mode) so in-flight visits finish the way they began.
 */
class WorkflowModeService
{
    public const MODE_KEY = 'workflow_mode';

    public const RECEPTION_PAYMENTS_KEY = 'billing_only.reception_receives_payment';

    /** Permissions this service granted to reception, so only those are revoked later. */
    public const RECEPTION_GRANTED_KEY = 'billing_only.reception_granted_permissions';

    public const RECEPTION_ROLE = 'receptionist';

    /** What reception needs to act as cashier: take payments, print receipts, run a cash session. */
    public const RECEPTION_CASHIER_PERMISSIONS = [
        'billing.receive-payment',
        'billing.receive-partial-payment',
        'billing.receive-split-payment',
        'billing.confirm-payment',
        'billing.reprint-receipt',
        'billing.print-invoice',
        'billing.view-payment-history',
        'workflow.manage-billing-queue',
        'cashier.sessions.open',
        'cashier.sessions.close',
        'cashier.sessions.view',
    ];

    public function forFacility(Facility|int|null $facility): WorkflowMode
    {
        $facilityId = $facility instanceof Facility ? $facility->id : $facility;
        if (! $facilityId) {
            return WorkflowMode::Full;
        }

        return WorkflowMode::tryFrom((string) $this->value($facilityId, self::MODE_KEY)) ?? WorkflowMode::Full;
    }

    public function isBillingOnly(Visit $visit): bool
    {
        return $visit->workflow_mode === WorkflowMode::BillingOnly;
    }

    public function facilityIsBillingOnly(Facility|int|null $facility): bool
    {
        return $this->forFacility($facility) === WorkflowMode::BillingOnly;
    }

    /**
     * Reception may receive payments only while the facility runs billing-only.
     */
    public function receptionReceivesPayment(Facility|int|null $facility): bool
    {
        $facilityId = $facility instanceof Facility ? $facility->id : $facility;

        return $facilityId
            && $this->facilityIsBillingOnly($facilityId)
            && filter_var($this->value($facilityId, self::RECEPTION_PAYMENTS_KEY) ?? false, FILTER_VALIDATE_BOOL);
    }

    public function update(Facility|int $facility, WorkflowMode $mode, bool $receptionReceivesPayment, $actor): void
    {
        $facilityId = $facility instanceof Facility ? $facility->id : $facility;

        DB::transaction(function () use ($facilityId, $mode, $receptionReceivesPayment, $actor): void {
            $old = [
                'workflow_mode' => $this->forFacility($facilityId)->value,
                'reception_receives_payment' => filter_var($this->value($facilityId, self::RECEPTION_PAYMENTS_KEY) ?? false, FILTER_VALIDATE_BOOL),
            ];

            FacilitySetting::query()->updateOrCreate(
                ['facility_id' => $facilityId, 'key' => self::MODE_KEY],
                ['value' => $mode->value, 'type' => 'string', 'group' => 'workflow', 'is_public' => false],
            );
            FacilitySetting::query()->updateOrCreate(
                ['facility_id' => $facilityId, 'key' => self::RECEPTION_PAYMENTS_KEY],
                ['value' => $receptionReceivesPayment ? '1' : '0', 'type' => 'boolean', 'group' => 'workflow', 'is_public' => false],
            );

            $granted = $this->syncReceptionCashierPermissions(
                $facilityId,
                $mode === WorkflowMode::BillingOnly && $receptionReceivesPayment,
            );

            $new = ['workflow_mode' => $mode->value, 'reception_receives_payment' => $receptionReceivesPayment];
            if ($granted !== null) {
                $new['reception_permissions_changed'] = $granted;
            }
            if ($old !== $new) {
                ActivityLog::query()->create([
                    'user_id' => $actor?->id,
                    'event' => 'facility_workflow_mode_updated',
                    'subject_type' => Facility::class,
                    'subject_id' => $facilityId,
                    'old_values' => $old,
                    'new_values' => $new,
                    'ip_address' => request()?->ip(),
                    'user_agent' => request()?->userAgent(),
                ]);
            }
        });
    }

    /**
     * Restore reception cashier permissions wherever the switch is on, e.g.
     * after the role seeder re-synced role permissions from scratch.
     */
    public function reapplyReceptionCashierPermissions(): void
    {
        FacilitySetting::query()
            ->where('key', self::RECEPTION_PAYMENTS_KEY)
            ->pluck('facility_id')
            ->filter(fn (int $facilityId) => $this->receptionReceivesPayment($facilityId))
            ->each(fn (int $facilityId) => $this->syncReceptionCashierPermissions($facilityId, true));
    }

    /**
     * Grant reception the cashier permissions it lacks, or revoke exactly the
     * ones granted earlier. Permissions an administrator gave reception
     * directly are never touched.
     *
     * @return array{granted?: list<string>, revoked?: list<string>}|null
     */
    private function syncReceptionCashierPermissions(int $facilityId, bool $enabled): ?array
    {
        $role = Role::query()->where('name', self::RECEPTION_ROLE)->first();
        if (! $role) {
            return null;
        }

        $previouslyGranted = json_decode((string) $this->value($facilityId, self::RECEPTION_GRANTED_KEY), true) ?: [];
        $change = null;

        if ($enabled) {
            $missing = Permission::query()
                ->whereIn('name', self::RECEPTION_CASHIER_PERMISSIONS)
                ->pluck('name')
                ->reject(fn (string $name) => $role->hasPermissionTo($name))
                ->values()
                ->all();
            if ($missing !== []) {
                $role->givePermissionTo($missing);
                $change = ['granted' => $missing];
            }
            $tracked = array_values(array_unique([...$previouslyGranted, ...$missing]));
        } else {
            if ($previouslyGranted !== []) {
                $revoke = Permission::query()->whereIn('name', $previouslyGranted)->pluck('name')->all();
                $role->revokePermissionTo($revoke);
                $change = ['revoked' => $revoke];
            }
            $tracked = [];
        }

        FacilitySetting::query()->updateOrCreate(
            ['facility_id' => $facilityId, 'key' => self::RECEPTION_GRANTED_KEY],
            ['value' => json_encode($tracked), 'type' => 'json', 'group' => 'workflow', 'is_public' => false],
        );
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $change;
    }

    private function value(int $facilityId, string $key): ?string
    {
        return FacilitySetting::query()->where('facility_id', $facilityId)->where('key', $key)->value('value');
    }
}
