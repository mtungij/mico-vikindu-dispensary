<?php

namespace Tests\Feature;

use App\Enums\PayerType;
use App\Enums\RchService;
use App\Models\LaboratoryTest;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Services\ServicePricingService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HekimaDispensaryCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HekimaDispensaryCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalogue_seeds_prices_and_lab_tests_and_is_safe_to_rerun(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(HekimaDispensaryCatalogSeeder::class);
        $this->seed(HekimaDispensaryCatalogSeeder::class);

        $expected = [
            'HK-KUBEMBESHA' => 1000, 'HK-DELIVERY' => 40000, 'HK-DRESS-MINOR' => 3000, 'HK-DRESS-MODERATE' => 5000,
            'HK-DRESS-MAJOR' => 10000, 'HK-DRESS-EXTENSIVE' => 15000, 'HK-CIRCUMCISION' => 25000, 'HK-DENTAL' => 15000,
            RchService::Ultrasound->value => 20000,
            'HK-UPT' => 2000, 'HK-STOOL' => 2000, 'HK-BSMRDT' => 2000, 'HK-URINE' => 2000, 'HK-URINALYSIS' => 5000,
            'HK-HB' => 5000, 'HK-FBG' => 3000, 'HK-RBG' => 3000, 'HK-RPR' => 4000, 'HK-BGROUP' => 3000,
            'HK-HPYLORI' => 7000, 'HK-WIDAL' => 5000,
        ];
        $pricing = app(ServicePricingService::class);
        foreach ($expected as $code => $amount) {
            $service = Service::query()->where('code', $code)->sole();
            $this->assertTrue($service->is_active && $service->requires_payment, $code);
            $this->assertSame((float) $amount, (float) $pricing->resolvePriceForPatient($service, PayerType::Cash), $code);
            $this->assertSame(1, ServicePrice::query()->where('service_id', $service->id)->where('payer_type', 'cash')->where('is_active', true)->count(), $code);
        }

        $this->assertSame('procedure', Service::query()->where('code', 'HK-CIRCUMCISION')->sole()->service_type->value);
        $this->assertSame('dental_service', Service::query()->where('code', 'HK-DENTAL')->sole()->service_type->value);
        $this->assertSame(12, LaboratoryTest::query()->where('code', 'like', 'HK-%')->count());
        $this->assertSame(8, LaboratoryTest::query()->where('code', 'HK-URINALYSIS')->sole()->parameters()->count());
        $this->assertSame('composite', LaboratoryTest::query()->where('code', 'HK-WIDAL')->sole()->result_type->value);
        $this->assertSame('HK-HB', LaboratoryTest::query()->where('code', 'HK-HB')->sole()->service->code);

        // A price edited in the app is versioned back to the list price, keeping history.
        $widal = Service::query()->where('code', 'HK-WIDAL')->sole();
        $pricing->createPriceVersion($widal, ['payer_type' => 'cash', 'amount' => 6000, 'currency' => 'TZS'], null);
        $this->seed(HekimaDispensaryCatalogSeeder::class);
        $this->assertSame(5000.0, (float) $pricing->resolvePriceForPatient($widal, PayerType::Cash));
        $this->assertSame(3, ServicePrice::query()->where('service_id', $widal->id)->count());
    }
}
