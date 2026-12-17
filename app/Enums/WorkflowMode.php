<?php

namespace App\Enums;

enum WorkflowMode: string
{
    /** Full clinical workflow: triage, laboratory results, dispensing and stock. */
    case Full = 'full';

    /** Cash-only payment control: reception, doctor orders and cashier; no clinical follow-through. */
    case BillingOnly = 'billing_only';

    public function label(): string
    {
        return match ($this) {
            self::Full => 'Mtiririko kamili',
            self::BillingOnly => 'Kufuatilia malipo pekee',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Full => 'Triage, maabara (sampuli na majibu), famasi (dispensing na stock) na mapitio ya daktari.',
            self::BillingOnly => 'Wagonjwa wa cash tu: reception anasajili na kulipisha consultation, daktari anachagua vipimo na dawa, cashier analipisha. Hakuna ufuatiliaji wa maabara, famasi wala stock.',
        };
    }
}
