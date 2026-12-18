<?php

namespace Database\Seeders;

use App\Enums\LaboratoryResultType as R;
use App\Enums\RchService;
use App\Models\Department;
use App\Models\Facility;
use App\Models\LaboratoryReferenceRange;
use App\Models\LaboratoryTest;
use App\Models\LaboratoryTestCategory;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePrice;
use App\Models\SpecimenType;
use App\Services\ServicePricingService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Hekima Dispensary (Uyole, Mbeya) price list: procedures and laboratory tests
 * with cash prices.
 *
 * Safe to run repeatedly in production:
 *   php artisan db:seed --class=HekimaDispensaryCatalogSeeder --force
 *
 * Services are matched by code and updated in place. A changed price closes
 * the old price (kept as history) and opens a new one; an unchanged price is
 * left alone.
 */
class HekimaDispensaryCatalogSeeder extends Seeder
{
    /** [name, code, service type, service category code, department code, cash price] */
    private const SERVICES = [
        ['Kubembesha Watoto', 'HK-KUBEMBESHA', 'procedure', 'PRO', null, 1000],
        ['Kujifungua (Delivery)', 'HK-DELIVERY', 'procedure', 'PRO', null, 40000],
        ['Dressing - Minor', 'HK-DRESS-MINOR', 'procedure', 'PRO', null, 3000],
        ['Dressing - Moderate', 'HK-DRESS-MODERATE', 'procedure', 'PRO', null, 5000],
        ['Dressing - Major', 'HK-DRESS-MAJOR', 'procedure', 'PRO', null, 10000],
        ['Dressing - Extensive', 'HK-DRESS-EXTENSIVE', 'procedure', 'PRO', null, 15000],
        ['Circumcision', 'HK-CIRCUMCISION', 'procedure', 'PRO', null, 25000],
        ['Dental Service', 'HK-DENTAL', 'dental_service', 'DEN', 'DEN', 15000],
    ];

    /** The RCH ultrasound already exists (RchWorkflowServiceSeeder); only its price is set. */
    private const ULTRASOUND_PRICE = 20000;

    /**
     * [name, code, test category code, specimen code, turnaround minutes, cash price, parameters]
     * Parameter: [name, code, result type, unit, normal low, normal high, critical low, critical high]
     */
    private const LAB_TESTS = [
        ['UPT (Urine Pregnancy Test)', 'HK-UPT', 'SERO', 'URI', 15, 2000, [
            ['hCG', 'HCG', R::PositiveNegative, null, null, null, null, null],
        ]],
        ['Stool (Macro / Micro)', 'HK-STOOL', 'PARA', 'STL', 30, 2000, [
            ['Macroscopy', 'STOOL-MACRO', R::Text, null, null, null, null, null],
            ['Microscopy', 'STOOL-MICRO', R::Text, null, null, null, null, null],
        ]],
        ['B/S / MRDT (Malaria)', 'HK-BSMRDT', 'PARA', 'WB', 20, 2000, [
            ['Malaria parasites', 'MPS', R::PositiveNegative, null, null, null, null, null],
        ]],
        ['Urine (Macro / Micro)', 'HK-URINE', 'MICRO', 'URI', 30, 2000, [
            ['Macroscopy', 'URINE-MACRO', R::Text, null, null, null, null, null],
            ['Microscopy', 'URINE-MICRO', R::Text, null, null, null, null, null],
        ]],
        ['Urinalysis', 'HK-URINALYSIS', 'CHEM', 'URI', 20, 5000, [
            ['Protein', 'UA-PRO', R::Text, null, null, null, null, null],
            ['Glucose', 'UA-GLU', R::Text, null, null, null, null, null],
            ['Ketones', 'UA-KET', R::Text, null, null, null, null, null],
            ['Blood', 'UA-BLD', R::Text, null, null, null, null, null],
            ['Leukocytes', 'UA-LEU', R::Text, null, null, null, null, null],
            ['Nitrite', 'UA-NIT', R::Text, null, null, null, null, null],
            ['pH', 'UA-PH', R::Numeric, null, 4.5, 8, null, null],
            ['Specific gravity', 'UA-SG', R::Numeric, null, 1.005, 1.030, null, null],
        ]],
        ['HB (Haemoglobin)', 'HK-HB', 'HEMA', 'WB', 15, 5000, [
            ['Haemoglobin', 'HGB', R::Numeric, 'g/dL', 11, 17, 6, 20],
        ]],
        ['Blood Sugar - FBG (Fasting)', 'HK-FBG', 'CHEM', 'WB', 10, 3000, [
            ['Fasting blood glucose', 'FBG', R::Numeric, 'mmol/L', 3.9, 5.6, 2.5, 25],
        ]],
        ['Blood Sugar - RBG (Random)', 'HK-RBG', 'CHEM', 'WB', 10, 3000, [
            ['Random blood glucose', 'RBG', R::Numeric, 'mmol/L', 3.9, 7.8, 2.5, 25],
        ]],
        ['RPR / VDRL', 'HK-RPR', 'SERO', 'SER', 20, 4000, [
            ['RPR / VDRL', 'RPR', R::ReactiveNonReactive, null, null, null, null, null],
        ]],
        ['Blood Grouping', 'HK-BGROUP', 'HEMA', 'WB', 15, 3000, [
            ['ABO group', 'ABO', R::Text, null, null, null, null, null],
            ['Rhesus (Rh)', 'RH', R::PositiveNegative, null, null, null, null, null],
        ]],
        ['H. Pylori', 'HK-HPYLORI', 'SERO', 'SER', 20, 7000, [
            ['H. pylori', 'HPY', R::PositiveNegative, null, null, null, null, null],
        ]],
        ['Widal', 'HK-WIDAL', 'SERO', 'SER', 30, 5000, [
            ['S. Typhi O', 'WIDAL-O', R::Text, null, null, null, null, null],
            ['S. Typhi H', 'WIDAL-H', R::Text, null, null, null, null, null],
        ]],
    ];

    private const SERVICE_CATEGORIES = [
        'PRO' => ['Procedures', 'procedure'],
        'DEN' => ['Dental', 'dental'],
        'LAB' => ['Laboratory', 'laboratory'],
    ];

    private const TEST_CATEGORIES = [
        'HEMA' => 'Haematology',
        'CHEM' => 'Chemistry',
        'MICRO' => 'Microbiology',
        'SERO' => 'Serology',
        'PARA' => 'Parasitology',
    ];

    private const SPECIMENS = [
        'WB' => ['Whole Blood', 'EDTA Tube'],
        'SER' => ['Serum', 'Plain Tube'],
        'URI' => ['Urine', 'Sterile Container'],
        'STL' => ['Stool', 'Stool Container'],
    ];

    public function run(): void
    {
        foreach (Facility::query()->get() as $facility) {
            DB::transaction(fn () => $this->seedFacility($facility));
            $this->command?->info("Hekima catalogue seeded for {$facility->name}.");
        }
    }

    private function seedFacility(Facility $facility): void
    {
        $departments = Department::query()->where('facility_id', $facility->id)->pluck('id', 'code');

        foreach (self::SERVICES as [$name, $code, $type, $categoryCode, $departmentCode, $price]) {
            $service = $this->service($facility, $code, [
                'service_category_id' => $this->serviceCategory($facility, $categoryCode)->id,
                'department_id' => $departmentCode ? ($departments[$departmentCode] ?? null) : null,
                'name' => $name,
                'service_type' => $type,
            ]);
            $this->cashPrice($service, $price);
        }

        $ultrasound = Service::query()->where('facility_id', $facility->id)->where('code', RchService::Ultrasound->value)->first();
        if ($ultrasound) {
            $ultrasound->update(['requires_payment' => true, 'is_active' => true]);
            $this->cashPrice($ultrasound, self::ULTRASOUND_PRICE);
        } else {
            $this->command?->warn("{$facility->name}: Ultrasound (".RchService::Ultrasound->value.') haipo. Endesha RchWorkflowServiceSeeder kwanza, kisha endesha seeder hii tena.');
        }

        $labCategory = $this->serviceCategory($facility, 'LAB');
        foreach (self::LAB_TESTS as [$name, $code, $testCategoryCode, $specimenCode, $turnaround, $price, $parameters]) {
            $service = $this->service($facility, $code, [
                'service_category_id' => $labCategory->id,
                'department_id' => $departments['LAB'] ?? null,
                'name' => $name,
                'service_type' => 'laboratory_test',
            ]);
            $this->cashPrice($service, $price);

            $test = LaboratoryTest::query()->updateOrCreate(
                ['facility_id' => $facility->id, 'code' => $code],
                [
                    'service_id' => $service->id,
                    'laboratory_test_category_id' => $this->testCategory($facility, $testCategoryCode)->id,
                    'specimen_type_id' => $this->specimen($facility, $specimenCode)->id,
                    'name' => $name,
                    'result_type' => count($parameters) > 1 ? R::Composite : $parameters[0][2],
                    'turnaround_time_minutes' => $turnaround,
                    'is_active' => true,
                ],
            );

            foreach ($parameters as $index => [$parameterName, $parameterCode, $resultType, $unit, $low, $high, $criticalLow, $criticalHigh]) {
                $parameter = $test->parameters()->updateOrCreate(
                    ['code' => $parameterCode],
                    [
                        'facility_id' => $facility->id,
                        'name' => $parameterName,
                        'result_type' => $resultType,
                        'unit' => $unit,
                        'critical_low' => $criticalLow,
                        'critical_high' => $criticalHigh,
                        'sort_order' => $index + 1,
                        'show_on_report' => true,
                        'is_active' => true,
                    ],
                );

                if ($low !== null || $high !== null) {
                    LaboratoryReferenceRange::query()->updateOrCreate(
                        ['facility_id' => $facility->id, 'laboratory_test_id' => $test->id, 'laboratory_test_parameter_id' => $parameter->id, 'gender' => null],
                        ['lower_limit' => $low, 'upper_limit' => $high, 'unit' => $unit, 'is_active' => true],
                    );
                }
            }
        }
    }

    private function service(Facility $facility, string $code, array $attributes): Service
    {
        $service = Service::withTrashed()->firstOrNew(['facility_id' => $facility->id, 'code' => $code]);
        $service->fill([...$attributes, 'requires_payment' => true, 'is_active' => true]);
        $service->save();
        if ($service->trashed()) {
            $service->restore();
        }

        return $service;
    }

    /** Keep the current cash price, or version it when the amount changed. */
    private function cashPrice(Service $service, int $amount): void
    {
        $current = ServicePrice::query()
            ->where('service_id', $service->id)
            ->where('payer_type', 'cash')
            ->where('is_active', true)
            ->latest('id')
            ->first();

        if ($current && (float) $current->amount === (float) $amount) {
            return;
        }

        app(ServicePricingService::class)->createPriceVersion($service, [
            'payer_type' => 'cash',
            'amount' => $amount,
            'currency' => 'TZS',
            'effective_from' => today(),
            'is_active' => true,
        ], null);
    }

    private function serviceCategory(Facility $facility, string $code): ServiceCategory
    {
        [$name, $type] = self::SERVICE_CATEGORIES[$code];

        return ServiceCategory::query()->firstOrCreate(
            ['facility_id' => $facility->id, 'code' => $code],
            ['name' => $name, 'category_type' => $type, 'is_active' => true],
        );
    }

    private function testCategory(Facility $facility, string $code): LaboratoryTestCategory
    {
        return LaboratoryTestCategory::query()->firstOrCreate(
            ['facility_id' => $facility->id, 'code' => $code],
            ['name' => self::TEST_CATEGORIES[$code], 'is_active' => true],
        );
    }

    private function specimen(Facility $facility, string $code): SpecimenType
    {
        [$name, $container] = self::SPECIMENS[$code];

        return SpecimenType::query()->firstOrCreate(
            ['facility_id' => $facility->id, 'code' => $code],
            ['name' => $name, 'container_type' => $container, 'is_active' => true],
        );
    }
}
