<?php

namespace Database\Seeders;

use App\Enums\ServiceType;
use App\Models\DosageForm;
use App\Models\Facility;
use App\Models\Medicine;
use App\Models\MedicineCategory;
use App\Models\MedicineRoute;
use App\Models\MedicineUnit;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePrice;
use App\Services\ServicePricingService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Hekima Pharmacy medicine and product list (320 items, HARDEX ERP export
 * of 2026-12-18) with cash prices.
 *
 * Built for the billing-only workflow: it creates the catalogue and prices
 * only. No stock is received, because stock is not tracked in that mode.
 *
 * Safe to run repeatedly in production:
 *   php artisan db:seed --class=HekimaMedicineCatalogSeeder --force
 *
 * Items are matched by code (HKM-001 ... HKM-320) and updated in place. A
 * changed price closes the old price (kept as history) and opens a new one;
 * an unchanged price is left alone. The cash price is the retail price, or
 * the wholesale price when the export has no retail price.
 */
class HekimaMedicineCatalogSeeder extends Seeder
{
    /** Export category => [medicine category code, display name]. */
    private const CATEGORIES = [
        'ANTPAIN' => ['ANAL', 'Analgesics'],
        'ANTIBIOTIC' => ['ANTI', 'Antibiotics'],
        'ANTIMALARIA' => ['MALA', 'Antimalarials'],
        'ANTIHISTAMINE' => ['HIST', 'Antihistamines'],
        'SUPPLIMENTS' => ['SUPP', 'Supplements'],
        'ANTIVIRUS' => ['ANTV', 'Antivirals'],
        'MEDICAL SUPPLIES' => ['MSUP', 'Medical Supplies'],
        'MEDICAL DIVICES' => ['MDEV', 'Medical Devices'],
        'COSMETICS' => ['COSM', 'Cosmetics'],
        'ANTIPROTOZOA' => ['APRO', 'Antiprotozoals'],
        'ANTICOUGH' => ['COUG', 'Cough and Cold'],
        'ANTIHYPERTENSIVE' => ['AHTN', 'Antihypertensives'],
        'ANTIHAEMOROIDS' => ['HAEM', 'Antihaemorrhoidals'],
        'ANTICONSTIPATION' => ['LAXA', 'Laxatives'],
        'ANTIINFRAMATORY' => ['AINF', 'Anti-inflammatories'],
        'ANTIALLERGES' => ['ALRG', 'Anti-allergics'],
        'ANTIHELIMINTIC' => ['AHEL', 'Anthelmintics'],
        'ANTIFUNGAL' => ['AFUN', 'Antifungals'],
        'ANTIACID' => ['ACID', 'Antacids'],
        'ANTIDIARHEA' => ['ADIA', 'Antidiarrhoeals'],
        'ANTICOUGULANT' => ['ACOA', 'Anticoagulants'],
        'ANTIHEMETIC' => ['AEME', 'Antiemetics'],
        'MAJI MAKUBWA' => ['IVF', 'IV Fluids (Maji Makubwa)'],
        'OTHERS' => ['OTHR', 'Others'],
    ];

    /** Categories sold without a prescription. */
    private const NON_PRESCRIPTION = ['COSMETICS', 'MEDICAL SUPPLIES', 'MEDICAL DIVICES'];

    /** Export unit => [unit symbol, unit name, dosage form code, route code]. */
    private const UNITS = [
        'tab' => ['tab', 'Tablet', 'TAB', 'PO'],
        'cap' => ['cap', 'Capsule', 'CAP', 'PO'],
        'bottle' => ['btl', 'Bottle', null, null],
        'vial' => ['vial', 'Vial', 'INJ', null],
        'amp' => ['amp', 'Ampoule', 'INJ', null],
        'tube' => ['tube', 'Tube', 'CRM', 'TOP'],
        'pcs' => ['pcs', 'Piece', null, null],
        'kit' => ['kit', 'Kit', null, null],
        'pack' => ['pack', 'Pack', null, null],
        'box' => ['box', 'Box', null, null],
        'blister' => ['blister', 'Blister', null, null],
        'strip' => ['strip', 'Strip', null, null],
    ];

    /** [code, name, export category, export unit, retail price, wholesale price] */
    public const PRODUCTS = [
        ['HKM-001', 'VITAMIN K INJ', 'SUPPLIMENTS', 'amp', 3000, 0],
        ['HKM-002', 'ABITOL TABS 4MG', 'SUPPLIMENTS', 'tab', 150, 0],
        ['HKM-003', 'ACECLOFENAC TABS 100MG', 'ANTPAIN', 'pcs', 150, 0],
        ['HKM-004', 'ACRASON CREAM', 'ANTIBIOTIC', 'tube', 3500, 0],
        ['HKM-005', 'ACTION TABS', 'ANTPAIN', 'tab', 125, 0],
        ['HKM-006', 'ACYCLOVIRY CREAM', 'ANTIVIRUS', 'tube', 3500, 0],
        ['HKM-007', 'ACYCLOVIRY TABS 200MG', 'ANTIVIRUS', 'tab', 250, 0],
        ['HKM-008', 'ADRENALINE INJ', 'ANTIHISTAMINE', 'amp', 2000, 0],
        ['HKM-009', 'ADULT DIPPER PINO TEX', 'MEDICAL SUPPLIES', 'pcs', 1500, 15000],
        ['HKM-010', 'AHA SOAP', 'COSMETICS', 'pcs', 3000, 0],
        ['HKM-011', 'ALBENDAZOLE SYRUP', 'ANTIPROTOZOA', 'bottle', 1500, 0],
        ['HKM-012', 'ALBENDAZOLE TABS 200MG', 'ANTIPROTOZOA', 'tab', 250, 0],
        ['HKM-013', 'ALBENDAZOLE TABS 400MG', 'ANTIPROTOZOA', 'tab', 500, 0],
        ['HKM-014', 'ALU SUSPENSI0N 60ML', 'ANTIMALARIA', 'bottle', 7000, 0],
        ['HKM-015', 'ALU TABS', 'ANTIMALARIA', 'tab', 167, 0],
        ['HKM-016', 'ALU TABS 12', 'ANTIMALARIA', 'tab', 167, 0],
        ['HKM-017', 'ALU TABS 18', 'ANTIMALARIA', 'tab', 167, 0],
        ['HKM-018', 'ALU TABS 24', 'ANTIMALARIA', 'tab', 146, 0],
        ['HKM-019', 'AMBRODIL SYRUP 100ML', 'ANTICOUGH', 'bottle', 3000, 0],
        ['HKM-020', 'AMINIPHYLINE INJ', 'ANTIHISTAMINE', 'amp', 3000, 0],
        ['HKM-021', 'AMINOPHLINE 100MG TABS', 'ANTIHYPERTENSIVE', 'tab', 100, 0],
        ['HKM-022', 'AMLODIPINE TABS 10MG', 'ANTIHYPERTENSIVE', 'tab', 300, 0],
        ['HKM-023', 'AMLODIPINE TABS 5MG', 'ANTIHYPERTENSIVE', 'tab', 150, 0],
        ['HKM-024', 'AMOXCLAVE TABS 625MG', 'ANTIBIOTIC', 'tab', 500, 293],
        ['HKM-025', 'AMOXYCILLIN CAPS 250MG', 'ANTIBIOTIC', 'tab', 100, 0],
        ['HKM-026', 'AMOXYCILLIN SUSP 100ML', 'ANTIBIOTIC', 'bottle', 2000, 0],
        ['HKM-027', 'AMOXYCLAVE SUSP 100ML', 'ANTIBIOTIC', 'bottle', 7000, 0],
        ['HKM-028', 'AMPICLOX CAPS 500MG', 'ANTIBIOTIC', 'tab', 200, 0],
        ['HKM-029', 'AMPICLOX SUSP 100ML', 'ANTIBIOTIC', 'bottle', 3000, 0],
        ['HKM-030', 'ANNUSAL OINT', 'ANTIHAEMOROIDS', 'tube', 16000, 0],
        ['HKM-031', 'ANNUSAL SAPOSTORIES', 'ANTIHAEMOROIDS', 'cap', 1800, 0],
        ['HKM-032', 'APDILY H SYRUP 100ML', 'ANTICOUGH', 'bottle', 4000, 0],
        ['HKM-033', 'ASCARD TABS 75', 'ANTPAIN', 'tab', 100, 0],
        ['HKM-034', 'AZITHROMYCIN SUSPENSION', 'ANTIBIOTIC', 'bottle', 3500, 0],
        ['HKM-035', 'AZITHROMYCIN TABS 500MG', 'ANTIBIOTIC', 'tab', 1000, 0],
        ['HKM-036', 'BABY CHEECK WIPES PACK', 'MEDICAL DIVICES', 'pack', 4500, 0],
        ['HKM-037', 'BABY CHEECK PACK 8 ,KG 11-18', 'MEDICAL DIVICES', 'pcs', 500, 4500],
        ['HKM-038', 'BABY CHEEK PACK 10 KG 7-14', 'MEDICAL DIVICES', 'pcs', 500, 4500],
        ['HKM-039', 'BABY CHEEK PACK 12 KG 4-9', 'MEDICAL SUPPLIES', 'pcs', 500, 4500],
        ['HKM-040', 'BABY CHEEK PACK 14- KG 3-6', 'MEDICAL SUPPLIES', 'pcs', 500, 4500],
        ['HKM-041', 'BABY GRIPE WATER 100ML', 'ANTICONSTIPATION', 'bottle', 3000, 0],
        ['HKM-042', 'BABY JOHNSON LOTION 200ML', 'COSMETICS', 'bottle', 10000, 0],
        ['HKM-043', 'BABY JOHNSON LOTION 300ML', 'COSMETICS', 'bottle', 12000, 0],
        ['HKM-044', 'BABY JONSON CREAM 200ML', 'COSMETICS', 'bottle', 8000, 0],
        ['HKM-045', 'BBE SOLUTION', 'MEDICAL SUPPLIES', 'bottle', 2000, 0],
        ['HKM-046', 'BELLADONA SYRUP', 'ANTIINFRAMATORY', 'bottle', 3000, 0],
        ['HKM-047', 'BENDROFLUMETHIAZIDE', 'ANTIHYPERTENSIVE', 'tab', 150, 0],
        ['HKM-048', 'BENYLIN PAEDIATRIC SYRUP 100ML', 'ANTICOUGH', 'bottle', 15000, 0],
        ['HKM-049', 'BETHAMESASON CREAM', 'ANTIALLERGES', 'tube', 2500, 0],
        ['HKM-050', 'BETHAMESASON OINT', 'ANTIALLERGES', 'tube', 2500, 0],
        ['HKM-051', 'BETROZOLE SYRUP', 'ANTIHISTAMINE', 'bottle', 5000, 0],
        ['HKM-052', 'BISACODLY TABS 5MG', 'ANTICONSTIPATION', 'tab', 100, 0],
        ['HKM-053', 'BORIC ACID EAR DROP', 'ANTIHELIMINTIC', 'bottle', 2000, 0],
        ['HKM-054', 'BROZEN SYRUP 100ML', 'ANTICOUGH', 'bottle', 4000, 0],
        ['HKM-055', 'BRUSTAN TABSA', 'ANTPAIN', 'tab', 300, 0],
        ['HKM-056', 'BUMPIE WIPES', 'MEDICAL SUPPLIES', 'kit', 4500, 0],
        ['HKM-057', 'BURN CREAM', 'ANTIBIOTIC', 'tube', 3000, 0],
        ['HKM-058', 'CALAMINE LOTION 100ML', 'ANTIFUNGAL', 'bottle', 2000, 0],
        ['HKM-059', 'CALPOL SYRUP 100ML', 'ANTPAIN', 'bottle', 12000, 0],
        ['HKM-060', 'CALPOL SYRUP 60ML', 'ANTPAIN', 'bottle', 8500, 0],
        ['HKM-061', 'CAPTOPRIL TABS 25MG', 'ANTIHYPERTENSIVE', 'tab', 200, 0],
        ['HKM-062', 'CARBAMAZEPINE TABS 200MG', 'ANTIHYPERTENSIVE', 'tab', 200, 0],
        ['HKM-063', 'CAROFIT TABS', 'SUPPLIMENTS', 'tab', 600, 0],
        ['HKM-064', 'CARVEDIROL TABS 12.5MG', 'ANTIHYPERTENSIVE', 'tab', 300, 0],
        ['HKM-065', 'CASTOL OIL', 'ANTICONSTIPATION', 'bottle', 4500, 0],
        ['HKM-066', 'CEFIXIME SYRUP', 'ANTIBIOTIC', 'bottle', 14000, 0],
        ['HKM-067', 'CEFIXIME TABS 400MG', 'ANTIBIOTIC', 'tab', 1400, 0],
        ['HKM-068', 'CEPHALEXIN 250MG', 'ANTIBIOTIC', 'cap', 168, 0],
        ['HKM-069', 'CEPHALEXIN SUSP 100ML', 'ANTIBIOTIC', 'bottle', 5000, 0],
        ['HKM-070', 'CERAVE', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-071', 'CERAVE HYDRATING', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-072', 'CERUVE CREAM', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-073', 'CETAPHIL', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-074', 'CETRIZINE 10MG', 'ANTIALLERGES', 'tab', 100, 0],
        ['HKM-075', 'CETRIZINE SYRUP 30MG', 'ANTIALLERGES', 'bottle', 2500, 0],
        ['HKM-076', 'CIPROFLOXACIN 500MG TABS', 'ANTIBIOTIC', 'tab', 150, 0],
        ['HKM-077', 'CIPROFLOXACIN EYES DROPS', 'ANTIHELIMINTIC', 'bottle', 3000, 0],
        ['HKM-078', 'CITAL SOLUTION 100ML', 'ANTIBIOTIC', 'bottle', 9000, 0],
        ['HKM-079', 'CLARYTHROMYCINE 500MG TABS', 'ANTIBIOTIC', 'tab', 1500, 0],
        ['HKM-080', 'CLOMIPHEN TABS 50MG', 'SUPPLIMENTS', 'tab', 600, 0],
        ['HKM-081', 'CLOTRIMAZOLE CREAM 1%', 'ANTIFUNGAL', 'tube', 1500, 0],
        ['HKM-082', 'CLOTRIMAZOLE V CREAM', 'ANTIFUNGAL', 'tube', 3000, 0],
        ['HKM-083', 'CLOTRIMQZOLE VAGINA PESSARIES 100MG', 'ANTIFUNGAL', 'tab', 500, 0],
        ['HKM-084', 'CO-TRIMOXAZOLE SYRUP 100ML', 'ANTIBIOTIC', 'bottle', 2000, 0],
        ['HKM-085', 'COCOA BUTTER CREAM', 'COSMETICS', 'bottle', 25000, 0],
        ['HKM-086', 'COFFINIL SYRUP 100ML', 'ANTICOUGH', 'bottle', 3000, 0],
        ['HKM-087', 'COFTA', 'ANTIALLERGES', 'pcs', 300, 0],
        ['HKM-088', 'COLDRIL CAPS', 'ANTIHISTAMINE', 'cap', 200, 0],
        ['HKM-089', 'COLDRIL SYRUP 100ML', 'ANTICOUGH', 'bottle', 3000, 0],
        ['HKM-090', 'COLLAGEN SERUM', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-091', 'CONDOM DUME', 'MEDICAL SUPPLIES', 'blister', 1000, 0],
        ['HKM-092', 'CONDOM KISS', 'MEDICAL SUPPLIES', 'blister', 2000, 0],
        ['HKM-093', 'CORD CLAMP', 'MEDICAL DIVICES', 'pcs', 1500, 0],
        ['HKM-094', 'COTRIMOXAZOLE TABS 480MG', 'ANTIBIOTIC', 'tab', 75, 0],
        ['HKM-095', 'COTTON WOOL 100MG', 'MEDICAL SUPPLIES', 'pcs', 2000, 0],
        ['HKM-096', 'CREEEP BANDAGE 10CM', 'MEDICAL SUPPLIES', 'pcs', 2500, 0],
        ['HKM-097', 'CREEP BANDAGE 15CM', 'MEDICAL SUPPLIES', 'pcs', 3000, 0],
        ['HKM-098', 'CREEP BANDAGE 5CM', 'MEDICAL DIVICES', 'pcs', 1500, 0],
        ['HKM-099', 'CREEP BANDAGE 7.5CM', 'MEDICAL DIVICES', 'pcs', 2000, 0],
        ['HKM-100', 'CUETTIE PACK 14 3-8KG', 'MEDICAL SUPPLIES', 'pack', 321, 0],
        ['HKM-101', 'DAWA TATU', 'ANTPAIN', 'tab', 125, 0],
        ['HKM-102', 'DAWA YA MBA', 'ANTIFUNGAL', 'bottle', 1500, 0],
        ['HKM-103', 'DELEASED SYRUP PADIEDRIC 100ML', 'ANTICOUGH', 'bottle', 4000, 0],
        ['HKM-104', 'DEPO', 'OTHERS', 'vial', 2000, 0],
        ['HKM-105', 'DETTOL SOLUTION 125ML', 'ANTIBIOTIC', 'bottle', 5000, 0],
        ['HKM-106', 'DEXACHLORO EYES DROP', 'ANTIHELIMINTIC', 'bottle', 3000, 0],
        ['HKM-107', 'DEXANEO EYES DROP', 'ANTIBIOTIC', 'bottle', 2000, 0],
        ['HKM-108', 'DEXTROSE 5% DRIP 500 ML', 'MEDICAL SUPPLIES', 'bottle', 1500, 1200],
        ['HKM-109', 'DICLOFENAC GELL', 'ANTPAIN', 'tube', 1500, 0],
        ['HKM-110', 'DICLOFENAC INJ 75 MG', 'ANTPAIN', 'pcs', 3000, 170],
        ['HKM-111', 'DICLOFENAC TABS 50MG', 'ANTPAIN', 'tab', 50, 0],
        ['HKM-112', 'DICLOPAR ACTIVE GELL', 'ANTPAIN', 'tube', 3500, 0],
        ['HKM-113', 'DICLOPAR MR TABS', 'ANTPAIN', 'tab', 200, 0],
        ['HKM-114', 'DICLOPAR TABS 550MG', 'ANTPAIN', 'tab', 100, 0],
        ['HKM-115', 'DOXYCYCLINE CAPS 100MG', 'ANTIBIOTIC', 'cap', 150, 0],
        ['HKM-116', 'DR COLD SYRUP 100ML', 'ANTICOUGH', 'bottle', 4000, 0],
        ['HKM-117', 'DUPHASTONE TABS 10MG', 'SUPPLIMENTS', 'tab', 2000, 0],
        ['HKM-118', 'EKELFIN TABS', 'ANTIMALARIA', 'tab', 1000, 0],
        ['HKM-119', 'ENALOPRIL 5MG TABS', 'ANTIHYPERTENSIVE', 'tab', 500, 0],
        ['HKM-120', 'ENEMAX SOLUTION', 'ANTICONSTIPATION', 'bottle', 1000, 0],
        ['HKM-121', 'ENTEZMA 30G OINT', 'ANTIBIOTIC', 'tube', 9000, 0],
        ['HKM-122', 'EOS', 'COSMETICS', 'bottle', 25000, 0],
        ['HKM-123', 'EPHEDRINE EYES DROP', 'ANTIHELIMINTIC', 'bottle', 2500, 0],
        ['HKM-124', 'ERECTO 100MG', 'SUPPLIMENTS', 'tab', 4000, 0],
        ['HKM-125', 'ERECTO 50MG', 'SUPPLIMENTS', 'tab', 2000, 0],
        ['HKM-126', 'ERYTHROMYCIN', 'ANTIBIOTIC', 'tab', 134, 0],
        ['HKM-127', 'ERYTHROMYCIN SUSP 100ML', 'ANTIBIOTIC', 'bottle', 3000, 0],
        ['HKM-128', 'ESOMEPRAZOLE CAPS 40MG', 'ANTIACID', 'cap', 400, 0],
        ['HKM-129', 'EXAMINATION GLOVES (LATEX)', 'MEDICAL SUPPLIES', 'box', 7000, 7000],
        ['HKM-130', 'FABRIC PLASTER', 'MEDICAL SUPPLIES', 'pcs', 100, 0],
        ['HKM-131', 'FASTUMM GEL 30G', 'ANTPAIN', 'tube', 9000, 0],
        ['HKM-132', 'FEFO TABS', 'SUPPLIMENTS', 'tab', 100, 0],
        ['HKM-133', 'FINASTERIDE TABS 5MG', 'ANTIINFRAMATORY', 'tab', 900, 0],
        ['HKM-134', 'FLAMMAR MX', 'ANTPAIN', 'tab', 600, 0],
        ['HKM-135', 'FLUCAMOX CAPS', 'ANTIBIOTIC', 'cap', 700, 0],
        ['HKM-136', 'FLUCAMOX SUSP 100ML', 'ANTIBIOTIC', 'bottle', 12000, 0],
        ['HKM-137', 'FLUCODAY', 'ANTIHISTAMINE', 'cap', 700, 0],
        ['HKM-138', 'FLUCONAZOLE CAPS 200MG', 'ANTIFUNGAL', 'cap', 1000, 0],
        ['HKM-139', 'FUNBACT A CREAM', 'ANTIBIOTIC', 'tube', 4000, 0],
        ['HKM-140', 'FUROSEMIDE TABS 40MG', 'ANTIHYPERTENSIVE', 'tab', 50, 0],
        ['HKM-141', 'GAUZE BANDAGE', 'MEDICAL SUPPLIES', 'pcs', 500, 0],
        ['HKM-142', 'GENTAMYCIN EYE DROP', 'ANTIHISTAMINE', 'bottle', 2000, 0],
        ['HKM-143', 'GENTAMYCIN INJ 80MG', 'ANTIBIOTIC', 'amp', 0, 200],
        ['HKM-144', 'GENTRISONE CREAM 10G', 'ANTIHISTAMINE', 'tube', 4000, 0],
        ['HKM-145', 'GEODERM CREAM', 'ANTIFUNGAL', 'tube', 4000, 0],
        ['HKM-146', 'GINSOMIN CAPS', 'SUPPLIMENTS', 'cap', 1500, 0],
        ['HKM-147', 'GIVING SET', 'MEDICAL SUPPLIES', 'pcs', 1000, 400],
        ['HKM-148', 'GLIBENCLAMIDE TABS 5MG', 'ANTIHYPERTENSIVE', 'tab', 50, 0],
        ['HKM-149', 'GLOWING PLUS 250ML', 'COSMETICS', 'bottle', 24000, 0],
        ['HKM-150', 'GLUCOSE POWDER', 'SUPPLIMENTS', 'pcs', 1000, 0],
        ['HKM-151', 'GLUTA BERRY', 'COSMETICS', 'bottle', 16000, 0],
        ['HKM-152', 'GLUTA WHITE SHOWER CREAM', 'COSMETICS', 'bottle', 30000, 0],
        ['HKM-153', 'GOFEN CAPS 400MG', 'ANTIHISTAMINE', 'cap', 700, 0],
        ['HKM-154', 'GOODMORNING SYRUP 100ML', 'ANTICOUGH', 'bottle', 3000, 0],
        ['HKM-155', 'GRISEOFULVIN TABS', 'ANTIFUNGAL', 'tab', 400, 0],
        ['HKM-156', 'GV SOLUTION', 'MEDICAL SUPPLIES', 'bottle', 1500, 0],
        ['HKM-157', 'GYNAZOLE CREAM', 'ANTIFUNGAL', 'tube', 12000, 0],
        ['HKM-158', 'GYNAZOLE PESSARIES', 'ANTIFUNGAL', 'cap', 3000, 0],
        ['HKM-159', 'HALOPERIDOL TABS 1.5MG', 'ANTIHYPERTENSIVE', 'tab', 150, 0],
        ['HKM-160', 'HEDON TABS', 'ANTPAIN', 'tab', 125, 0],
        ['HKM-161', 'HEMOVITY SYRUP', 'SUPPLIMENTS', 'bottle', 6000, 0],
        ['HKM-162', 'HQ PADS', 'MEDICAL SUPPLIES', 'kit', 4000, 0],
        ['HKM-163', 'HYDROCORTISONE CREAM', 'ANTIALLERGES', 'tube', 2500, 0],
        ['HKM-164', 'HYDROCORTISONE INJ', 'ANTIALLERGES', 'vial', 1100, 0],
        ['HKM-165', 'HYDROGEN PEROXIDE 3% MOUTH WASH', 'MEDICAL SUPPLIES', 'bottle', 2000, 0],
        ['HKM-166', 'HYDROGEN PEROXIDE 6%', 'MEDICAL SUPPLIES', 'bottle', 1500, 0],
        ['HKM-167', 'HYOSCINE TABS 10MG', 'ANTPAIN', 'tab', 200, 0],
        ['HKM-168', 'IBUPROFEN SYRUP 100ML', 'ANTPAIN', 'bottle', 2500, 0],
        ['HKM-169', 'IBUPROFEN TABS 200MG', 'ANTPAIN', 'tab', 67, 0],
        ['HKM-170', 'INDOCIN', 'ANTPAIN', 'cap', 100, 0],
        ['HKM-171', 'ISOSORBIDE 10MG', 'ANTIHYPERTENSIVE', 'tab', 250, 0],
        ['HKM-172', 'JOINT SAPPORT TABS', 'SUPPLIMENTS', 'tab', 800, 0],
        ['HKM-173', 'JUNIOR CARE SYRUP 10OML', 'ANTICOUGH', 'bottle', 4000, 0],
        ['HKM-174', 'KETOCONAZOLE CREAM 2%', 'ANTPAIN', 'tube', 3000, 0],
        ['HKM-175', 'KETOPROFEN GELL', 'ANTPAIN', 'tube', 6500, 0],
        ['HKM-176', 'KISSKIDS PACK 10 6-9KG', 'MEDICAL SUPPLIES', 'pack', 400, 0],
        ['HKM-177', 'LACTULOSE SULUTION 100ML', 'ANTICONSTIPATION', 'bottle', 7000, 0],
        ['HKM-178', 'LANSOPRAZOLE 30MG CA0PS', 'ANTIACID', 'cap', 400, 0],
        ['HKM-179', 'LANSYEDE WHITE', 'COSMETICS', 'bottle', 10000, 0],
        ['HKM-180', 'LEMON FRUITS BODY SCRUB', 'COSMETICS', 'bottle', 12000, 0],
        ['HKM-181', 'LIGNOCAIN INJ', 'OTHERS', 'vial', 1300, 0],
        ['HKM-182', 'LOPERAMIDE CAPS 2G', 'ANTIDIARHEA', 'cap', 200, 0],
        ['HKM-183', 'LORATADINE TABS 10MG', 'ANTIALLERGES', 'tab', 200, 0],
        ['HKM-184', 'LOSARTAN 50MG TABS', 'ANTIHYPERTENSIVE', 'tab', 150, 0],
        ['HKM-185', 'LOSARTAN H 62.5MG', 'ANTIHYPERTENSIVE', 'tab', 200, 0],
        ['HKM-186', 'MAGNISSIUM TABS', 'ANTIACID', 'tab', 50, 0],
        ['HKM-187', 'MAJ MADOGO', 'MAJI MAKUBWA', 'bottle', 500, 0],
        ['HKM-188', 'MAJI MAKUBWA', 'MAJI MAKUBWA', 'bottle', 1000, 0],
        ['HKM-189', 'MALAFIN TABS', 'ANTIMALARIA', 'tab', 1000, 0],
        ['HKM-190', 'MAMA DELIVER KIT', 'MEDICAL SUPPLIES', 'box', 25000, 0],
        ['HKM-191', 'MARTENITY PAD', 'MEDICAL SUPPLIES', 'pcs', 7000, 0],
        ['HKM-192', 'MCHINA', 'SUPPLIMENTS', 'tab', 7000, 0],
        ['HKM-193', 'MCHINA 2 WHOLE SALE', 'SUPPLIMENTS', 'pcs', 13000, 13000],
        ['HKM-194', 'MEBENDAZOLE SYRUP', 'ANTIPROTOZOA', 'bottle', 2000, 0],
        ['HKM-195', 'MEBENDAZOLE TABS 100MG', 'ANTIPROTOZOA', 'tab', 50, 0],
        ['HKM-196', 'MEFENAMIC ACID TABS 250MG', 'ANTPAIN', 'tab', 200, 0],
        ['HKM-197', 'MELOXCUM INJ', 'ANTPAIN', 'amp', 5000, 0],
        ['HKM-198', 'MELOXCUM TABS 15MG', 'ANTPAIN', 'tab', 300, 0],
        ['HKM-199', 'MELOXCUM TABS 7.5MG', 'ANTPAIN', 'tab', 200, 0],
        ['HKM-200', 'METFORMIN TABS 500MG', 'ANTICOUGULANT', 'tab', 100, 0],
        ['HKM-201', 'METHYLDOPA TABS 250', 'ANTIHYPERTENSIVE', 'tab', 200, 0],
        ['HKM-202', 'METOCLOPROMIDE INJ 5MG', 'ANTIHISTAMINE', 'amp', 0, 500],
        ['HKM-203', 'METOCLOPROMIDE SYRUP', 'ANTIHISTAMINE', 'bottle', 7000, 0],
        ['HKM-204', 'METOCLOPROMIDE TABS 10MG', 'ANTIHEMETIC', 'tab', 200, 0],
        ['HKM-205', 'METRONIDAZOLE INJ', 'ANTIBIOTIC', 'vial', 5000, 0],
        ['HKM-206', 'METRONIDAZOLE SYRUP 100ML', 'ANTIPROTOZOA', 'bottle', 2000, 0],
        ['HKM-207', 'METRONIDAZOLE TABS 200MG', 'ANTIBIOTIC', 'tab', 50, 0],
        ['HKM-208', 'MICONAZOLE CREAM 2%', 'ANTIFUNGAL', 'tube', 2000, 0],
        ['HKM-209', 'MICONAZOLE ORAL GEL', 'ANTIFUNGAL', 'tube', 3000, 0],
        ['HKM-210', 'MIFUPEN TABS', 'ANTPAIN', 'tab', 125, 0],
        ['HKM-211', 'MOLATO LOTION', 'COSMETICS', 'bottle', 20000, 0],
        ['HKM-212', 'MOLATO OIL', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-213', 'MONTELUCAST SODIUM 10MG TABS', 'ANTIHISTAMINE', 'tab', 400, 0],
        ['HKM-214', 'MUCOLYN ADULT SYRUP 100ML', 'ANTICOUGH', 'bottle', 3000, 0],
        ['HKM-215', 'MUCOLYN PAEDIATRIC SYRUP', 'ANTICOUGH', 'bottle', 3000, 0],
        ['HKM-216', 'MULTIVITAMINS SYRUP 100ML', 'ANTICONSTIPATION', 'bottle', 3000, 0],
        ['HKM-217', 'MULTIVITAMINS TABS', 'SUPPLIMENTS', 'tab', 150, 0],
        ['HKM-218', 'MUPIROCIN OINT', 'ANTIALLERGES', 'tube', 7000, 0],
        ['HKM-219', 'MUSCLE PLUS TABS', 'ANTPAIN', 'tab', 250, 0],
        ['HKM-220', 'NAT B CAPS', 'SUPPLIMENTS', 'cap', 700, 0],
        ['HKM-221', 'NEURO SUPPORT TABS', 'SUPPLIMENTS', 'tab', 600, 0],
        ['HKM-222', 'NEUROVITY', 'SUPPLIMENTS', 'tab', 500, 0],
        ['HKM-223', 'NIFEDIPINE TABS 20MG', 'ANTIHYPERTENSIVE', 'tab', 50, 0],
        ['HKM-224', 'NITROFRANTOIN TANS 100MG', 'ANTIBIOTIC', 'tab', 150, 0],
        ['HKM-225', 'NIVEA DEODRANT', 'COSMETICS', 'bottle', 6000, 0],
        ['HKM-226', 'NOR T TABS', 'ANTIBIOTIC', 'tab', 400, 0],
        ['HKM-227', 'NORETHISTERONE TABS', 'SUPPLIMENTS', 'tab', 1000, 0],
        ['HKM-228', 'NORFLOXACILLIN TABS 400MG', 'ANTIBIOTIC', 'tab', 300, 0],
        ['HKM-229', 'NORMAL SALINE DRIP 500ML', 'MEDICAL SUPPLIES', 'bottle', 1500, 1200],
        ['HKM-230', 'NORMAL SALINE NASAL DROP', 'ANTIHELIMINTIC', 'pcs', 3000, 0],
        ['HKM-231', 'NOSIC TABS', 'ANTIHEMETIC', 'tab', 450, 0],
        ['HKM-232', 'NYSTATIN SUSP 30ML', 'ANTIFUNGAL', 'bottle', 2500, 0],
        ['HKM-233', 'OMEPRAZOLE CAPS 20MG', 'ANTIACID', 'cap', 100, 0],
        ['HKM-234', 'ORODAS 3TABS', 'ANTIMALARIA', 'tab', 833, 0],
        ['HKM-235', 'ORS SUTCHETS', 'ANTIDIARHEA', 'pcs', 500, 0],
        ['HKM-236', 'OSTEO CARE TABS', 'ANTPAIN', 'tab', 900, 0],
        ['HKM-237', 'P2 1TABS', 'SUPPLIMENTS', 'tab', 3000, 0],
        ['HKM-238', 'PALMERS COCOA BUTTER OIL', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-239', 'PANADO ADVANCE', 'ANTPAIN', 'tab', 150, 0],
        ['HKM-240', 'PANTOPRAZOLE INJ 40', 'ANTIACID', 'vial', 4500, 0],
        ['HKM-241', 'PANTOPRAZOLE TABS 40MG', 'ANTIACID', 'tab', 300, 0],
        ['HKM-242', 'PAPAYA SERUM', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-243', 'PARACETAMOL INJ', 'ANTPAIN', 'bottle', 8000, 0],
        ['HKM-244', 'PARACETAMOL SYRUP 100ML', 'ANTPAIN', 'bottle', 1500, 0],
        ['HKM-245', 'PARACETAMOL TABS 500MG', 'ANTPAIN', 'tab', 50, 0],
        ['HKM-246', 'PEDZINC TABS 20MG', 'ANTIDIARHEA', 'tab', 100, 0],
        ['HKM-247', 'PEN V', 'ANTIBIOTIC', 'tab', 100, 0],
        ['HKM-248', 'PENADUR INJ', 'ANTIBIOTIC', 'vial', 0, 800],
        ['HKM-249', 'PERSOL 5 GELL 20G', 'ANTIHISTAMINE', 'tube', 6000, 0],
        ['HKM-250', 'PHENOBARBITONE TABS 30MG', 'ANTIHYPERTENSIVE', 'box', 100, 0],
        ['HKM-251', 'PIRITON SYRUP', 'ANTIALLERGES', 'bottle', 2000, 0],
        ['HKM-252', 'PIRITON TABS 4MG', 'ANTIHISTAMINE', 'tab', 50, 0],
        ['HKM-253', 'PIROXICUM 20MG CAPS', 'ANTPAIN', 'cap', 100, 0],
        ['HKM-254', 'PLASTER ZINCOXIDE 2.5CM', 'MEDICAL DIVICES', 'pcs', 2000, 0],
        ['HKM-255', 'PLASTER ZINCOXIDE 5CM', 'MEDICAL SUPPLIES', 'pcs', 2500, 0],
        ['HKM-256', 'PLASTER ZINCOXIDE 7.5CM', 'MEDICAL SUPPLIES', 'pcs', 3000, 0],
        ['HKM-257', 'POP 10CM', 'MEDICAL SUPPLIES', 'pcs', 2000, 0],
        ['HKM-258', 'POP 7.5CM', 'MEDICAL DIVICES', 'pcs', 1500, 0],
        ['HKM-259', 'POVIDON SOLUTION 250ML', 'MEDICAL SUPPLIES', 'bottle', 5000, 0],
        ['HKM-260', 'POWERCELF INJ 1GM', 'ANTIBIOTIC', 'pcs', 800, 800],
        ['HKM-261', 'PPF INJECTION', 'ANTIBIOTIC', 'vial', 0, 800],
        ['HKM-262', 'PREDNISOLONE TABS 5MG', 'ANTIALLERGES', 'tab', 100, 0],
        ['HKM-263', 'PREGABALIN CAPS 75MG', 'ANTIACID', 'cap', 500, 0],
        ['HKM-264', 'PRINALY PAEDIATRIC SYRUP 100ML', 'ANTICOUGH', 'bottle', 2500, 0],
        ['HKM-265', 'PRINALYN ALDULT', 'ANTICOUGH', 'bottle', 3000, 0],
        ['HKM-266', 'PROMETHAZINE INJ', 'ANTIHEMETIC', 'amp', 1500, 0],
        ['HKM-267', 'PROMETHAZINE SYRUP 100ML', 'ANTIHEMETIC', 'bottle', 3000, 0],
        ['HKM-268', 'PROMETHAZINE TABS 25MG', 'ANTIHEMETIC', 'tab', 100, 0],
        ['HKM-269', 'QIANSOTO SKIN CARE', 'COSMETICS', 'bottle', 5000, 0],
        ['HKM-270', 'RELCER GEL 100ML SYRUP', 'ANTIACID', 'bottle', 3000, 0],
        ['HKM-271', 'RELCER GEL 180ML SYRUP', 'ANTIACID', 'bottle', 5000, 0],
        ['HKM-272', 'RINGER LACTATE 500ML', 'MEDICAL SUPPLIES', 'bottle', 1500, 1200],
        ['HKM-273', 'SAFI CREAM', 'ANTIBIOTIC', 'tube', 4500, 0],
        ['HKM-274', 'SALBUTAMOL TABS 4MG', 'ANTIHISTAMINE', 'tab', 50, 0],
        ['HKM-275', 'SCOTTS SEMULSION 100ML', 'ANTICONSTIPATION', 'bottle', 8000, 0],
        ['HKM-276', 'SEDITON PIRITON YELLOW SYRUP', 'ANTICOUGH', 'bottle', 3000, 0],
        ['HKM-277', 'SINAREST SYRUP 100ML', 'ANTICOUGH', 'bottle', 4500, 0],
        ['HKM-278', 'SKINDERM CREAM 15G', 'ANTIALLERGES', 'tube', 3000, 0],
        ['HKM-279', 'SKINDERM CREAM 30G', 'ANTIBIOTIC', 'tube', 4000, 0],
        ['HKM-280', 'SODIUM CROMOGLAYCATE', 'ANTIHELIMINTIC', 'bottle', 4000, 0],
        ['HKM-281', 'SOFT CARE WIPES', 'MEDICAL SUPPLIES', 'kit', 4500, 0],
        ['HKM-282', 'SOFTCARE PAD PINK', 'MEDICAL SUPPLIES', 'kit', 2000, 0],
        ['HKM-283', 'SONADERM CREAM 10G', 'ANTIALLERGES', 'tube', 3500, 0],
        ['HKM-284', 'SPIRIT SOLUTION 100ML', 'MEDICAL SUPPLIES', 'bottle', 1500, 0],
        ['HKM-285', 'SPIRONOLACTONE TABS 25MG', 'ANTIHYPERTENSIVE', 'tab', 250, 0],
        ['HKM-286', 'SUNBLOCK & SUNBURN OIL OIL', 'COSMETICS', 'bottle', 15000, 0],
        ['HKM-287', 'SURGICAL BLADES', 'MEDICAL DIVICES', 'pcs', 500, 0],
        ['HKM-288', 'SURGICAL GLOVES', 'MEDICAL SUPPLIES', 'strip', 1000, 0],
        ['HKM-289', 'SYRINGE 10 CC', 'MEDICAL SUPPLIES', 'pcs', 500, 0],
        ['HKM-290', 'SYRINGE 2CC', 'MEDICAL SUPPLIES', 'pcs', 500, 80],
        ['HKM-291', 'SYRINGE 5CC', 'MEDICAL SUPPLIES', 'pcs', 500, 80],
        ['HKM-292', 'TAMSULOSIN TABS 0.4MG', 'ANTIINFRAMATORY', 'tab', 800, 0],
        ['HKM-293', 'TEBINAFINE TABS 250MG', 'ANTIFUNGAL', 'tab', 700, 0],
        ['HKM-294', 'TELMISATAN80MG+HYDROCHLOROTHIAZIDE 12.5 TABS', 'ANTIHYPERTENSIVE', 'tab', 400, 0],
        ['HKM-295', 'TERBINAFINE CREAM 15G', 'ANTIFUNGAL', 'tube', 6000, 0],
        ['HKM-296', 'TERBINAFINE TABS 250MG', 'ANTIFUNGAL', 'tab', 700, 0],
        ['HKM-297', 'TERMIDAL SYRUP', 'ANTPAIN', 'bottle', 3500, 0],
        ['HKM-298', 'TETRACYCLINE EYES OINT', 'ANTIBIOTIC', 'tube', 2000, 0],
        ['HKM-299', 'THERMOMETER', 'MEDICAL SUPPLIES', 'pcs', 5000, 0],
        ['HKM-300', 'TINIDAZOLE TABS 500MG', 'ANTIPROTOZOA', 'tab', 200, 0],
        ['HKM-301', 'TOFF PLUS CAPS', 'ANTIHISTAMINE', 'cap', 400, 0],
        ['HKM-302', 'TRAMADOL CAPS 50MG', 'ANTPAIN', 'cap', 300, 0],
        ['HKM-303', 'TRANAMIC INJ 100MG', 'ANTICOUGULANT', 'amp', 5000, 0],
        ['HKM-304', 'TRANEXAMIC ACID TABS 500MG', 'SUPPLIMENTS', 'tab', 1500, 0],
        ['HKM-305', 'TRIGAN D TABS', 'ANTPAIN', 'tab', 450, 0],
        ['HKM-306', 'UPT', 'MEDICAL SUPPLIES', 'pcs', 1000, 0],
        ['HKM-307', 'VASELINE BADOY WASH', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-308', 'VASELINE HEALTH BRIGHT', 'COSMETICS', 'bottle', 18000, 0],
        ['HKM-309', 'VEGA', 'SUPPLIMENTS', 'tab', 2000, 0],
        ['HKM-310', 'VIM TOILET CLEANCER 500 MLS', 'MEDICAL SUPPLIES', 'bottle', 8000, 0],
        ['HKM-311', 'VITAMIN B COMPLEX SYRUP 100ML', 'SUPPLIMENTS', 'bottle', 2000, 0],
        ['HKM-312', 'VITAMIN B COMPLEX TABS', 'SUPPLIMENTS', 'tab', 50, 0],
        ['HKM-313', 'VITAMIN C TABS', 'SUPPLIMENTS', 'tab', 150, 0],
        ['HKM-314', 'VIVIAN GELL', 'ANTPAIN', 'tube', 6500, 0],
        ['HKM-315', 'VOLIN GEL', 'ANTPAIN', 'tube', 5000, 0],
        ['HKM-316', 'WHITE FIELD OINT', 'ANTIFUNGAL', 'tube', 2000, 0],
        ['HKM-317', 'WHITE FIELD YA KOPO', 'ANTIFUNGAL', 'bottle', 2500, 0],
        ['HKM-318', 'XPEN INJECTION', 'ANTIBIOTIC', 'vial', 0, 800],
        ['HKM-319', 'ZECUF SYRUP 100ML', 'ANTICOUGH', 'bottle', 3500, 0],
        ['HKM-320', 'ZENTUSS SYRUP 100ML', 'ANTICOUGH', 'bottle', 4000, 0],
    ];

    public function run(): void
    {
        foreach (Facility::query()->get() as $facility) {
            DB::transaction(fn () => $this->seedFacility($facility));
            $this->command?->info('Hekima medicines seeded for '.$facility->name.' ('.count(self::PRODUCTS).' items).');
        }
    }

    public static function cashPriceFor(int $retail, int $wholesale): int
    {
        return $retail > 0 ? $retail : $wholesale;
    }

    private function seedFacility(Facility $facility): void
    {
        $serviceCategory = ServiceCategory::query()->firstOrCreate(
            ['facility_id' => $facility->id, 'code' => 'PHA'],
            ['name' => 'Pharmacy', 'category_type' => 'pharmacy', 'is_active' => true],
        );
        $forms = DosageForm::query()->where('facility_id', $facility->id)->pluck('id', 'code');
        $routes = MedicineRoute::query()->where('facility_id', $facility->id)->pluck('id', 'code');
        $categories = [];
        $units = [];

        foreach (self::PRODUCTS as [$code, $name, $categoryKey, $unitKey, $retail, $wholesale]) {
            $categories[$categoryKey] ??= $this->category($facility, $categoryKey);
            $units[$unitKey] ??= $this->unit($facility, $unitKey);
            [, , $formCode, $routeCode] = self::UNITS[$unitKey];
            $price = self::cashPriceFor($retail, $wholesale);

            $service = Service::withTrashed()->firstOrNew(['facility_id' => $facility->id, 'code' => $code]);
            $service->fill([
                'service_category_id' => $serviceCategory->id,
                'name' => $name,
                'service_type' => ServiceType::Medicine,
                'requires_payment' => true,
                'is_active' => true,
            ])->save();
            if ($service->trashed()) {
                $service->restore();
            }
            $this->cashPrice($service, $price);

            $medicine = Medicine::withTrashed()->firstOrNew(['facility_id' => $facility->id, 'code' => $code]);
            $medicine->fill([
                'medicine_category_id' => $categories[$categoryKey]->id,
                'dosage_form_id' => $formCode ? ($forms[$formCode] ?? null) : null,
                'default_route_id' => $routeCode ? ($routes[$routeCode] ?? null) : null,
                'purchase_unit_id' => $units[$unitKey]->id,
                'dispensing_unit_id' => $units[$unitKey]->id,
                'service_id' => $service->id,
                'name' => $name,
                'pack_size' => 1,
                'purchase_to_dispensing_factor' => 1,
                'default_dispensing_price' => $price,
                'prescription_required' => ! in_array($categoryKey, self::NON_PRESCRIPTION, true),
                'is_active' => true,
            ])->save();
            if ($medicine->trashed()) {
                $medicine->restore();
            }
        }
    }

    private function category(Facility $facility, string $key): MedicineCategory
    {
        [$code, $name] = self::CATEGORIES[$key];

        return MedicineCategory::query()->firstOrCreate(
            ['facility_id' => $facility->id, 'code' => $code],
            ['name' => $name, 'is_active' => true],
        );
    }

    /** Reuse a unit by symbol or by name (both are unique per facility). */
    private function unit(Facility $facility, string $key): MedicineUnit
    {
        [$symbol, $name] = self::UNITS[$key];

        $unit = MedicineUnit::withTrashed()->where('facility_id', $facility->id)->where('symbol', $symbol)->first()
            ?? MedicineUnit::withTrashed()->where('facility_id', $facility->id)->where('name', $name)->first()
            ?? MedicineUnit::query()->create(['facility_id' => $facility->id, 'symbol' => $symbol, 'name' => $name, 'is_active' => true]);

        if ($unit->trashed()) {
            $unit->restore();
        }

        return $unit;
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
}
