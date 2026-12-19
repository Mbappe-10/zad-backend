<?php

namespace App\Services\App\ZadAi;

/**
 * «مكتبة زاد للأكل والمشروبات»: what Zad AI knows about common Saudi / Hijazi / everyday dishes
 * and drinks, so it can advise on adding one. Curated by Zad Sync (not pulled from the internet).
 * Prices are typical small-shop ranges in SAR, a starting point only; the store's own numbers decide.
 *
 * kind: hot_drink | cold_drink | main | breakfast | dessert | snack | bread
 * seasons: winter | summer | ramadan | all      dayparts: breakfast | lunch | afternoon | dinner | late
 */
final class ZadAiFoodLibrary
{
    private const ITEMS = [
        // ---- Hot drinks
        ['n' => ['سحلب', 'سحلبيه'], 'label' => 'السحلب', 'kind' => 'hot_drink', 'seasons' => ['winter'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [8, 14], 'pairs' => ['المكسرات', 'القرفة'], 'note' => 'مشروب حليب حار وكثيف، يعشقه الناس في البرد'],
        ['n' => ['كرك', 'شاي كرك'], 'label' => 'الكرك', 'kind' => 'hot_drink', 'seasons' => ['all', 'winter'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [3, 7], 'pairs' => ['الفطاير', 'السمبوسة', 'الكيك'], 'note' => 'شاي بالحليب والهيل، رخيص وينطلب بكثرة ويرفع عدد الطلبات'],
        ['n' => ['قهوه سعوديه', 'قهوه عربيه', 'قهوه شقرا'], 'label' => 'القهوة السعودية', 'kind' => 'hot_drink', 'seasons' => ['all'], 'parts' => ['breakfast', 'afternoon'], 'price' => [5, 15], 'pairs' => ['التمر', 'المعمول'], 'note' => 'تُقدَّم مع التمر، وتنباع كثير في المناسبات ورمضان'],
        ['n' => ['شاي عدني'], 'label' => 'الشاي العدني', 'kind' => 'hot_drink', 'seasons' => ['all', 'winter'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [3, 6], 'pairs' => ['المعصوب', 'الفطاير'], 'note' => 'شاي بالحليب والبهارات، مشهور في الحجاز والجنوب'],
        ['n' => ['شاي', 'شاي احمر', 'شاي بالنعناع', 'شاي نعناع'], 'label' => 'الشاي', 'kind' => 'hot_drink', 'seasons' => ['all'], 'parts' => ['breakfast', 'afternoon', 'dinner', 'late'], 'price' => [1, 4], 'pairs' => ['أي وجبة'], 'note' => 'ربحه عالي جداً وتكلفته قليلة'],
        ['n' => ['زنجبيل', 'شاي زنجبيل'], 'label' => 'الزنجبيل', 'kind' => 'hot_drink', 'seasons' => ['winter'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [5, 10], 'pairs' => ['العسل', 'الليمون'], 'note' => 'يُطلب في البرد ومع الزكام'],
        ['n' => ['حليب بالزنجبيل', 'حليب زنجبيل'], 'label' => 'الحليب بالزنجبيل', 'kind' => 'hot_drink', 'seasons' => ['winter'], 'parts' => ['dinner', 'late'], 'price' => [6, 10], 'pairs' => ['الكيك'], 'note' => 'دافئ ومحبوب في ليالي الشتاء'],
        ['n' => ['هوت شوكلت', 'شوكولاته حاره', 'كاكاو'], 'label' => 'الشوكولاتة الحارة', 'kind' => 'hot_drink', 'seasons' => ['winter'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [10, 18], 'pairs' => ['الكوكيز'], 'note' => 'تجذب العائلات والأطفال في البرد'],
        ['n' => ['يانسون'], 'label' => 'اليانسون', 'kind' => 'hot_drink', 'seasons' => ['winter'], 'parts' => ['dinner', 'late'], 'price' => [4, 8], 'pairs' => [], 'note' => 'مشروب أعشاب هادي، طلبه أقل لكنه رخيص'],
        ['n' => ['قهوه تركيه'], 'label' => 'القهوة التركية', 'kind' => 'hot_drink', 'seasons' => ['all'], 'parts' => ['afternoon', 'dinner'], 'price' => [7, 14], 'pairs' => ['الحلا الشرقي'], 'note' => 'لجمهور يحب القهوة القوية'],
        ['n' => ['لاتيه', 'كابتشينو', 'سبانش لاتيه', 'امريكانو', 'فلات وايت'], 'label' => 'القهوة المختصة', 'kind' => 'hot_drink', 'seasons' => ['all'], 'parts' => ['breakfast', 'afternoon', 'dinner'], 'price' => [12, 22], 'pairs' => ['الكروسان', 'الكيك'], 'note' => 'تحتاج آلة إسبريسو ومحضّر، وربحها ممتاز'],
        // ---- Cold drinks
        ['n' => ['سوبيا'], 'label' => 'السوبيا', 'kind' => 'cold_drink', 'seasons' => ['ramadan', 'summer'], 'parts' => ['afternoon', 'dinner'], 'price' => [5, 12], 'pairs' => ['السمبوسة', 'الفول'], 'note' => 'مشروب حجازي شهير، ذروته في رمضان'],
        ['n' => ['تمر هندي'], 'label' => 'التمر الهندي', 'kind' => 'cold_drink', 'seasons' => ['ramadan', 'summer'], 'parts' => ['afternoon', 'dinner'], 'price' => [5, 10], 'pairs' => ['السمبوسة'], 'note' => 'مطلوب في رمضان والصيف'],
        ['n' => ['قمر الدين'], 'label' => 'قمر الدين', 'kind' => 'cold_drink', 'seasons' => ['ramadan'], 'parts' => ['dinner'], 'price' => [5, 10], 'pairs' => [], 'note' => 'مشروب رمضاني بامتياز'],
        ['n' => ['ليمون نعناع', 'ليمون بالنعناع', 'عصير ليمون'], 'label' => 'الليمون بالنعناع', 'kind' => 'cold_drink', 'seasons' => ['summer', 'all'], 'parts' => ['lunch', 'afternoon'], 'price' => [6, 12], 'pairs' => ['الوجبات الدسمة'], 'note' => 'يُطلب مع الغداء والحر'],
        ['n' => ['لبن', 'لبن عيران', 'عيران'], 'label' => 'اللبن', 'kind' => 'cold_drink', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner'], 'price' => [2, 5], 'pairs' => ['الكبسة', 'المندي', 'الشاورما'], 'note' => 'رفيق الكبسة والمندي، إضافة سهلة ترفع الفاتورة'],
        ['n' => ['عصير برتقال', 'برتقال'], 'label' => 'عصير البرتقال', 'kind' => 'cold_drink', 'seasons' => ['all'], 'parts' => ['breakfast', 'lunch'], 'price' => [6, 12], 'pairs' => ['الفطور'], 'note' => 'طازج يرفع الثقة بالمحل'],
        ['n' => ['عصير مانجو', 'مانجو'], 'label' => 'عصير المانجو', 'kind' => 'cold_drink', 'seasons' => ['summer'], 'parts' => ['afternoon', 'dinner'], 'price' => [8, 15], 'pairs' => [], 'note' => 'من الأكثر طلباً في الصيف'],
        ['n' => ['موهيتو'], 'label' => 'الموهيتو', 'kind' => 'cold_drink', 'seasons' => ['summer'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [10, 18], 'pairs' => [], 'note' => 'يحبه الشباب، وربحه عالي'],
        ['n' => ['ايس لاتيه', 'قهوه بارده', 'ايس كوفي'], 'label' => 'القهوة الباردة', 'kind' => 'cold_drink', 'seasons' => ['summer', 'all'], 'parts' => ['afternoon', 'dinner'], 'price' => [12, 20], 'pairs' => ['الكوكيز'], 'note' => 'تنباع طول السنة في الكافيهات'],
        ['n' => ['شاي مثلج', 'ايس تي'], 'label' => 'الشاي المثلج', 'kind' => 'cold_drink', 'seasons' => ['summer'], 'parts' => ['afternoon'], 'price' => [6, 12], 'pairs' => [], 'note' => 'رخيص التكلفة ومنعش'],
        ['n' => ['ماء', 'مويه', 'موية'], 'label' => 'الماء', 'kind' => 'cold_drink', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner'], 'price' => [1, 2], 'pairs' => ['أي وجبة'], 'note' => 'أساسي، لا تخليه ينقص'],
        // ---- Mains
        ['n' => ['كبسه', 'كبسه دجاج', 'كبسه لحم'], 'label' => 'الكبسة', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner'], 'price' => [20, 60], 'pairs' => ['اللبن', 'السلطة', 'الدقوس'], 'note' => 'طبق سعودي أساسي، والغداء ذروته'],
        ['n' => ['مندي', 'مندي دجاج', 'مندي لحم'], 'label' => 'المندي', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner'], 'price' => [25, 70], 'pairs' => ['اللبن', 'الشطة', 'السلطة'], 'note' => 'ينطلب كثير للعائلات والجمعات'],
        ['n' => ['مضغوط'], 'label' => 'المضغوط', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner'], 'price' => [25, 55], 'pairs' => ['اللبن', 'السلطة'], 'note' => 'منافس للكبسة بطعم مختلف'],
        ['n' => ['مقلقل'], 'label' => 'المقلقل', 'kind' => 'main', 'seasons' => ['all', 'winter'], 'parts' => ['dinner', 'late'], 'price' => [25, 45], 'pairs' => ['التميس', 'الشاي'], 'note' => 'لحم مقطع مع البصل، عشاء محبوب'],
        ['n' => ['مطبق', 'مطبق لحم', 'مطبق بيض'], 'label' => 'المطبق', 'kind' => 'snack', 'seasons' => ['all', 'ramadan'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [8, 20], 'pairs' => ['الشاي العدني'], 'note' => 'حجازي معروف، قوي في السهرة ورمضان'],
        ['n' => ['منتو'], 'label' => 'المنتو', 'kind' => 'main', 'seasons' => ['all', 'winter'], 'parts' => ['dinner'], 'price' => [15, 30], 'pairs' => ['اللبن'], 'note' => 'من الأكلات المحبوبة في الحجاز'],
        ['n' => ['سليق'], 'label' => 'السليق', 'kind' => 'main', 'seasons' => ['winter'], 'parts' => ['lunch', 'dinner'], 'price' => [20, 45], 'pairs' => ['الليمون', 'المخلل'], 'note' => 'طبق طائفي حجازي، يُحب في البرد'],
        ['n' => ['مثلوثه', 'المثلوثه'], 'label' => 'المثلوثة', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch'], 'price' => [25, 55], 'pairs' => ['السلطة'], 'note' => 'أرز ومكرونة وعدس، حجازية مشهورة'],
        ['n' => ['زربيان'], 'label' => 'الزربيان', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch'], 'price' => [25, 55], 'pairs' => ['السحاوق'], 'note' => 'أرز بالبهارات واللحم، مشهور في جدة'],
        ['n' => ['شاورما'], 'label' => 'الشاورما', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['dinner', 'late'], 'price' => [6, 25], 'pairs' => ['البطاطس', 'العصير'], 'note' => 'سريعة وتنباع بكثرة في الليل'],
        ['n' => ['برجر'], 'label' => 'البرجر', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner', 'late'], 'price' => [12, 35], 'pairs' => ['البطاطس', 'المشروب الغازي'], 'note' => 'للشباب والعائلات'],
        ['n' => ['بروستد'], 'label' => 'البروستد', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner'], 'price' => [15, 40], 'pairs' => ['الثومية', 'البطاطس'], 'note' => 'منافسته عالية، يحتاج جودة ثابتة'],
        ['n' => ['مكرونه بشاميل', 'بشاميل'], 'label' => 'المكرونة بالبشاميل', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner'], 'price' => [15, 30], 'pairs' => ['السلطة'], 'note' => 'محبوبة للعائلات'],
        ['n' => ['مرقوق'], 'label' => 'المرقوق', 'kind' => 'main', 'seasons' => ['winter'], 'parts' => ['lunch', 'dinner'], 'price' => [20, 40], 'pairs' => [], 'note' => 'نجدي دافئ للشتاء'],
        ['n' => ['جريش'], 'label' => 'الجريش', 'kind' => 'main', 'seasons' => ['winter', 'ramadan'], 'parts' => ['lunch', 'dinner'], 'price' => [15, 35], 'pairs' => ['اللبن'], 'note' => 'شتوي ورمضاني'],
        ['n' => ['قرصان'], 'label' => 'القرصان', 'kind' => 'main', 'seasons' => ['winter'], 'parts' => ['lunch', 'dinner'], 'price' => [20, 40], 'pairs' => [], 'note' => 'نجدي يُحب في البرد'],
        ['n' => ['حنيذ'], 'label' => 'الحنيذ', 'kind' => 'main', 'seasons' => ['all'], 'parts' => ['lunch'], 'price' => [35, 90], 'pairs' => ['الأرز', 'اللبن'], 'note' => 'لحم مطهو ببطء، فخم للمناسبات'],
        ['n' => ['شوربه', 'شوربه عدس', 'شوربه شوفان'], 'label' => 'الشوربة', 'kind' => 'main', 'seasons' => ['winter', 'ramadan'], 'parts' => ['dinner'], 'price' => [6, 15], 'pairs' => ['السمبوسة', 'الخبز'], 'note' => 'ذروتها في رمضان والبرد'],
        // ---- Breakfast & snacks
        ['n' => ['معصوب'], 'label' => 'المعصوب', 'kind' => 'breakfast', 'seasons' => ['all'], 'parts' => ['breakfast', 'afternoon'], 'price' => [10, 25], 'pairs' => ['الشاي العدني', 'الحليب'], 'note' => 'خبز وموز وعسل وقشطة، حجازي/جنوبي محبوب'],
        ['n' => ['مطازيز'], 'label' => 'المطازيز', 'kind' => 'main', 'seasons' => ['winter'], 'parts' => ['lunch', 'dinner'], 'price' => [20, 35], 'pairs' => [], 'note' => 'شتوية نجدية'],
        ['n' => ['فول', 'فول مدمس'], 'label' => 'الفول', 'kind' => 'breakfast', 'seasons' => ['all', 'ramadan'], 'parts' => ['breakfast', 'dinner'], 'price' => [5, 15], 'pairs' => ['التميس', 'الشاي'], 'note' => 'فطور الحجاز الأول، ويشتغل في سحور رمضان'],
        ['n' => ['تميس'], 'label' => 'التميس', 'kind' => 'bread', 'seasons' => ['all'], 'parts' => ['breakfast', 'dinner'], 'price' => [1, 4], 'pairs' => ['الفول', 'المقلقل', 'الجبن'], 'note' => 'خبز أفغاني محبوب في الحجاز، مكمّل ممتاز'],
        ['n' => ['بليله'], 'label' => 'البليلة', 'kind' => 'snack', 'seasons' => ['winter'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [5, 12], 'pairs' => ['الليمون', 'الكمون'], 'note' => 'حمص بالبهارات، شعبية حجازية في البرد'],
        ['n' => ['شكشوكه'], 'label' => 'الشكشوكة', 'kind' => 'breakfast', 'seasons' => ['all'], 'parts' => ['breakfast'], 'price' => [10, 20], 'pairs' => ['الخبز', 'الشاي'], 'note' => 'فطور سريع وتكلفته قليلة'],
        ['n' => ['عريكه'], 'label' => 'العريكة', 'kind' => 'breakfast', 'seasons' => ['winter'], 'parts' => ['breakfast'], 'price' => [15, 30], 'pairs' => ['القهوة'], 'note' => 'جنوبية دافئة بالعسل والسمن'],
        ['n' => ['فطاير', 'فطيره', 'فطاير جبن', 'فطاير زعتر'], 'label' => 'الفطاير', 'kind' => 'snack', 'seasons' => ['all'], 'parts' => ['breakfast', 'afternoon', 'late'], 'price' => [2, 8], 'pairs' => ['الكرك', 'الشاي'], 'note' => 'رخيصة وتنباع بالكمية'],
        ['n' => ['سمبوسه'], 'label' => 'السمبوسة', 'kind' => 'snack', 'seasons' => ['ramadan', 'all'], 'parts' => ['afternoon', 'dinner'], 'price' => [1, 3], 'pairs' => ['الشوربة', 'السوبيا'], 'note' => 'نجمة رمضان'],
        ['n' => ['بطاطس', 'بطاطس مقليه', 'فرايز'], 'label' => 'البطاطس', 'kind' => 'snack', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner', 'late'], 'price' => [4, 12], 'pairs' => ['البرجر', 'الشاورما'], 'note' => 'إضافة ربحها عالي'],
        ['n' => ['سلطه', 'سلطه خضار', 'تبوله', 'فتوش'], 'label' => 'السلطة', 'kind' => 'snack', 'seasons' => ['all', 'summer'], 'parts' => ['lunch', 'dinner'], 'price' => [5, 18], 'pairs' => ['الكبسة', 'المندي'], 'note' => 'تنباع أكثر كإضافة مع الوجبة'],
        ['n' => ['حمص', 'متبل'], 'label' => 'الحمص', 'kind' => 'snack', 'seasons' => ['all'], 'parts' => ['lunch', 'dinner'], 'price' => [6, 15], 'pairs' => ['الخبز', 'المشويات'], 'note' => 'مقبلات سهلة التحضير'],
        // ---- Desserts
        ['n' => ['لقيمات', 'لقيمات بالدبس'], 'label' => 'اللقيمات', 'kind' => 'dessert', 'seasons' => ['ramadan', 'winter'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [6, 15], 'pairs' => ['القهوة السعودية', 'الكرك'], 'note' => 'تنفجر مبيعاتها في رمضان والشتاء'],
        ['n' => ['كنافه'], 'label' => 'الكنافة', 'kind' => 'dessert', 'seasons' => ['ramadan', 'all'], 'parts' => ['dinner', 'late'], 'price' => [10, 30], 'pairs' => ['القهوة'], 'note' => 'حلا شرقي محبوب'],
        ['n' => ['بسبوسه'], 'label' => 'البسبوسة', 'kind' => 'dessert', 'seasons' => ['all', 'ramadan'], 'parts' => ['afternoon', 'dinner'], 'price' => [5, 15], 'pairs' => ['الشاي'], 'note' => 'تكلفتها قليلة وتنباع كقطع'],
        ['n' => ['ام علي'], 'label' => 'أم علي', 'kind' => 'dessert', 'seasons' => ['winter'], 'parts' => ['dinner', 'late'], 'price' => [10, 20], 'pairs' => [], 'note' => 'حلا حار للشتاء'],
        ['n' => ['مهلبيه'], 'label' => 'المهلبية', 'kind' => 'dessert', 'seasons' => ['all', 'ramadan'], 'parts' => ['dinner'], 'price' => [5, 12], 'pairs' => [], 'note' => 'خفيفة ورخيصة التحضير'],
        ['n' => ['معمول'], 'label' => 'المعمول', 'kind' => 'dessert', 'seasons' => ['ramadan', 'all'], 'parts' => ['afternoon'], 'price' => [2, 6], 'pairs' => ['القهوة السعودية'], 'note' => 'رفيق القهوة في العيد ورمضان'],
        ['n' => ['تمر', 'تمور'], 'label' => 'التمر', 'kind' => 'dessert', 'seasons' => ['all', 'ramadan'], 'parts' => ['afternoon'], 'price' => [3, 15], 'pairs' => ['القهوة السعودية'], 'note' => 'أساسي مع القهوة، وذروته في رمضان'],
        ['n' => ['كيك', 'كيكه', 'تشيز كيك'], 'label' => 'الكيك', 'kind' => 'dessert', 'seasons' => ['all'], 'parts' => ['afternoon', 'dinner'], 'price' => [10, 25], 'pairs' => ['القهوة المختصة', 'الكرك'], 'note' => 'يرفع متوسط فاتورة الكافيه'],
        ['n' => ['كريب'], 'label' => 'الكريب', 'kind' => 'dessert', 'seasons' => ['all'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [12, 25], 'pairs' => [], 'note' => 'يحبه الشباب والأطفال'],
        ['n' => ['ايسكريم', 'ايس كريم', 'بوظه'], 'label' => 'الآيسكريم', 'kind' => 'dessert', 'seasons' => ['summer'], 'parts' => ['afternoon', 'dinner', 'late'], 'price' => [5, 18], 'pairs' => [], 'note' => 'ذروته الصيف'],
        ['n' => ['حلاوه طحينيه', 'حلاوه'], 'label' => 'الحلاوة الطحينية', 'kind' => 'dessert', 'seasons' => ['winter'], 'parts' => ['breakfast'], 'price' => [4, 10], 'pairs' => ['الخبز'], 'note' => 'فطور شتوي شعبي'],
    ];

    private const KIND_LABELS = ['hot_drink' => 'مشروب حار', 'cold_drink' => 'مشروب بارد', 'main' => 'طبق رئيسي', 'breakfast' => 'فطور',
        'dessert' => 'حلا', 'snack' => 'مقبلات وخفايف', 'bread' => 'خبز'];

    private const PART_LABELS = ['breakfast' => 'الفطور', 'lunch' => 'الغداء', 'afternoon' => 'العصر', 'dinner' => 'العشاء', 'late' => 'السهرة'];

    private const SEASON_LABELS = ['winter' => 'الشتاء (نوفمبر–فبراير)', 'summer' => 'الصيف (مايو–سبتمبر)', 'ramadan' => 'رمضان', 'all' => 'طول السنة'];

    /** The library item named in a normalised message (longest name wins), or null. */
    public static function find(string $clean): ?array
    {
        $t = ' '.$clean.' ';
        $best = null;
        $bestLen = 0;
        foreach (self::all() as $item) {
            foreach ($item['n'] as $name) {
                $n = ZadAiLanguage::normalize($name);
                if ((str_contains($t, ' '.$n.' ') || str_contains($t, ' ال'.$n.' ')) && mb_strlen($n) > $bestLen) {
                    $best = $item;
                    $bestLen = mb_strlen($n);
                }
            }
        }

        return $best;
    }

    public static function count(): int
    {
        return count(self::all());
    }

    /** @return array<int, array> */
    public static function all(): array
    {
        return array_merge(self::ITEMS, ZadAiFoodLibraryMore::items());
    }

    /**
     * Approximate Ramadan dates (Umm al-Qura) — the production server has no Hijri calendar.
     * The two weeks before count too, since that is when shops prepare.
     */
    private const RAMADAN = [['2026-02-18', '2026-03-19'], ['2027-02-08', '2027-03-09'], ['2028-01-28', '2028-02-26'],
        ['2029-01-16', '2029-02-14'], ['2030-01-06', '2030-02-04'], ['2030-12-26', '2031-01-24']];

    public static function isRamadanTime(\Illuminate\Support\Carbon $date): bool
    {
        $d = $date->toDateString();
        foreach (self::RAMADAN as [$start, $end]) {
            if ($d >= \Illuminate\Support\Carbon::parse($start)->subDays(14)->toDateString() && $d <= $end) {
                return true;
            }
        }

        return false;
    }

    public static function kindLabel(string $k): string
    {
        return self::KIND_LABELS[$k] ?? $k;
    }

    public static function partLabels(array $parts): string
    {
        return implode(' و', array_map(fn ($p) => self::PART_LABELS[$p] ?? $p, $parts));
    }

    public static function seasonLabels(array $seasons): string
    {
        return implode('، ', array_map(fn ($s) => self::SEASON_LABELS[$s] ?? $s, $seasons));
    }

    /** Riyadh hour ranges that count as each part of the day. */
    public static function hours(string $part): array
    {
        return match ($part) {
            'breakfast' => [5, 11], 'lunch' => [11, 16], 'afternoon' => [15, 19], 'dinner' => [18, 23], 'late' => [22, 28], default => [0, 24],
        };
    }

    /** Is a season «now» for this month (Gregorian; Ramadan is flagged by the caller if known). */
    public static function inSeason(array $seasons, int|\Illuminate\Support\Carbon $when): bool
    {
        if (in_array('all', $seasons, true)) {
            return true;
        }
        $month = is_int($when) ? $when : $when->month;
        if (! is_int($when) && in_array('ramadan', $seasons, true) && self::isRamadanTime($when)) {
            return true;
        }

        return (in_array('winter', $seasons, true) && in_array($month, [11, 12, 1, 2], true))
            || (in_array('summer', $seasons, true) && in_array($month, [5, 6, 7, 8, 9], true));
    }
}
