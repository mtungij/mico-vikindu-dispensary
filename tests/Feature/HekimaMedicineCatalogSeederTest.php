<?php

namespace Tests\Feature;

use App\Enums\PayerType;
use App\Models\Facility;
use App\Models\Medicine;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Services\MedicineBillingReadinessService;
use App\Services\ServicePricingService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HekimaMedicineCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HekimaMedicineCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_medicine_list_seeds_billable_items_and_is_safe_to_rerun(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(HekimaMedicineCatalogSeeder::class);
        $this->seed(HekimaMedicineCatalogSeeder::class);

        $facility = Facility::query()->firstOrFail();
        $medicines = Medicine::query()->where('facility_id', $facility->id)->where('code', 'like', 'HKM-%')->get();
        $this->assertCount(320, $medicines);
        $this->assertSame(320, count(array_unique(array_column(HekimaMedicineCatalogSeeder::PRODUCTS, 0))));

        $pricing = app(ServicePricingService::class);
        $readiness = app(MedicineBillingReadinessService::class);
        foreach ($medicines as $medicine) {
            $this->assertTrue($readiness->inspectForPayer($medicine, $facility->id, PayerType::Cash)['ready'], $medicine->code);
            $this->assertSame(1, ServicePrice::query()->where('service_id', $medicine->service_id)->where('payer_type', 'cash')->where('is_active', true)->count(), $medicine->code);
        }

        $price = fn (string $code): float => (float) $pricing->resolvePriceForPatient(Service::query()->where('facility_id', $facility->id)->where('code', $code)->sole(), PayerType::Cash);
        $this->assertSame(3000.0, $price('HKM-001'));   // VITAMIN K INJ (retail)
        $this->assertSame(150.0, $price('HKM-002'));    // ABITOL TABS 4MG
        $gentamycin = Medicine::query()->where('facility_id', $facility->id)->where('name', 'GENTAMYCIN INJ 80MG')->sole();
        $this->assertSame(200.0, $price($gentamycin->code)); // no retail price: wholesale is used
        $this->assertSame('Ampoule', $gentamycin->dispensingUnit->name);
        $this->assertSame('INJ', $gentamycin->dosageForm?->code);

        $vitaminK = Medicine::query()->where('facility_id', $facility->id)->where('code', 'HKM-001')->sole();
        $this->assertSame('Supplements', $vitaminK->category->name);

        // A price edited in the app is versioned back to the list price, keeping history.
        $service = Service::query()->where('facility_id', $facility->id)->where('code', 'HKM-001')->sole();
        $pricing->createPriceVersion($service, ['payer_type' => 'cash', 'amount' => 3500, 'currency' => 'TZS'], null);
        $this->seed(HekimaMedicineCatalogSeeder::class);
        $this->assertSame(3000.0, $price('HKM-001'));
        $this->assertSame(3, ServicePrice::query()->where('service_id', $service->id)->count());
    }
}
