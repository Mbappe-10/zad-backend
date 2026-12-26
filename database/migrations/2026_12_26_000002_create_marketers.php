<?php

use App\Models\MarketerSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commission marketers: anyone signs in with Google, signs the contract and makes one coupon.
 * Everything starts switched off. The coupon itself lives with the other coupons (platform_records),
 * so the checkout accepts it like any other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketer_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(false);
            $table->boolean('registration_open')->default(true);
            $table->boolean('messages_enabled')->default(false);
            $table->decimal('discount_percent', 5, 2)->default(5);
            $table->decimal('discount_cap', 8, 2)->default(10);
            $table->decimal('min_subtotal', 8, 2)->default(50);
            $table->decimal('share_percent', 5, 2)->default(20);
            $table->decimal('min_payout', 8, 2)->default(50);
            $table->json('goals');
            $table->json('messages');
            $table->timestamps();
        });
        DB::table('marketer_settings')->insert(['goals' => json_encode(MarketerSetting::GOALS),
            'messages' => json_encode(MarketerSetting::MESSAGES, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()]);

        Schema::create('marketers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('nickname', 40);
            $table->string('phone', 30);
            // pending_contract → active ; suspended and cancelled by the owner only.
            $table->string('status', 30)->default('pending_contract')->index();
            $table->string('coupon_code', 40)->nullable()->unique();
            $table->foreignId('coupon_record_id')->nullable()->constrained('platform_records')->nullOnDelete();
            $table->boolean('coupon_on')->default(true); // the marketer's own switch
            $table->json('terms')->nullable(); // the numbers agreed when the contract was signed
            $table->string('message_frequency', 20)->default('daily'); // daily | every3 | off
            $table->unsignedTinyInteger('unanswered')->default(0);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->string('note', 500)->nullable(); // the owner's
            $table->timestamps();
        });

        Schema::create('marketer_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('marketer_id')->constrained('marketers')->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('orders')->restrictOnDelete();
            $table->string('coupon_code', 40);
            $table->string('discount_by', 20)->default('coupon'); // coupon | offer
            $table->decimal('share_percent', 5, 2);
            $table->decimal('gateway_fee', 8, 2);
            $table->decimal('amount', 10, 2)->nullable(); // written once, on delivery
            $table->timestamp('fixed_at')->nullable();
            $table->timestamp('voided_at')->nullable(); // cancelled or refunded after delivery
            $table->timestamps();
            $table->index(['marketer_id', 'fixed_at']);
        });

        Schema::create('marketer_rewards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('marketer_id')->constrained('marketers')->restrictOnDelete();
            $table->string('month', 7);
            $table->unsignedInteger('goal');
            $table->decimal('amount', 8, 2);
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
            $table->unique(['marketer_id', 'month', 'goal']);
        });

        Schema::create('marketer_payouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('marketer_id')->constrained('marketers')->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('reference', 80); // the bank transfer's number: the same transfer is never written twice
            $table->string('note', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['marketer_id', 'reference']);
        });

        Schema::create('marketer_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('marketer_id')->constrained('marketers')->cascadeOnDelete();
            $table->date('day');
            $table->timestamps();
            $table->unique(['marketer_id', 'day']);
        });

        if (Schema::hasTable('role_portal_records')
            && ! DB::table('role_portal_records')->where('role', 'marketer')->where('module', 'contract')->exists()) {
            // Draft: a lawyer reviews it, then the owner publishes it from «نماذج العقود». Nobody can sign a draft.
            DB::table('role_portal_records')->insert([
                'reference' => 'CONTRACT-MARKETER-DEFAULT-V1', 'role' => 'marketer', 'module' => 'contract',
                'title' => 'عقد المسوّق بالعمولة', 'status' => 'draft', 'version' => 1, 'content' => self::CONTRACT,
                'payload' => json_encode(['seal_label' => 'ZADSYNC PLATFORM'], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (['marketer_shares', 'marketer_payouts', 'marketer_rewards', 'marketer_orders', 'marketers', 'marketer_settings'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('role_portal_records')->where('reference', 'CONTRACT-MARKETER-DEFAULT-V1')->where('status', 'draft')->delete();
    }

    private const CONTRACT = <<<'TEXT'
1. موضوع العقد
يسوّق الطرف الثاني (المسوّق) لمنتجات الأسر المنتجة في منصة زاد سينك عن طريق كوبونه ورابطه، مقابل عمولة على الطلبات المؤهلة. لا ينشئ هذا العقد علاقة عمل ولا وكالة ولا شراكة.

2. خصم العميل
يحصل العميل على خصم 5٪ من قيمة المنتجات بحد أعلى 10 ريال، إذا كانت قيمة منتجاته 50 ريالاً أو أكثر بدون التوصيل. يُطبّق على الطلب عرض واحد فقط. إذا كان في المنصة عرض أوفر للعميل طُبّق العرض، ويبقى الطلب محسوباً للمسوّق.

3. العمولة
عمولة المسوّق 20٪ من المبلغ المتبقي لزاد سينك من الطلب بعد رسوم الدفع وخصم العميل. الطلب الذي تقل منتجاته عن 50 ريالاً لا ينطبق عليه الكوبون ولا عمولة فيه، وكذلك الطلب الذي لا يتبقى منه مبلغ لزاد سينك.

4. ثبوت العمولة
تظهر كل عملية شراء مدفوعة بكوبون المسوّق في حسابه مع حالتها. تكون العمولة معلّقة حتى يصل الطلب للعميل، ثم تثبت. الطلب الملغي أو المسترد لا عمولة فيه.

5. المكافآت
قد تضيف زاد سينك مكافآت شهرية تظهر شروطها في حساب المسوّق. تُحسب على الطلبات المسلّمة فقط، وللمنصة تغييرها للأشهر التالية.

6. الصرف
يطلب المسوّق صرف عمولته عن طريق الدعم الفني بناءً على تقريره، إذا بلغ رصيده الثابت 50 ريالاً أو أكثر. لا يوجد سحب تلقائي.

7. الكوبون
لكل مسوّق كوبون واحد ينشئه بنفسه ويستطيع إيقافه. أي كوبون آخر يكون عن طريق الدعم. لا يجوز أن يشبه الكوبون اسم زاد سينك أو كوبوناً آخر.

8. التزامات المسوّق
لا يستخدم كوبونه لطلباته الشخصية، ولا يرسل رسائل مزعجة، ولا يعد بما ليس في المنصة، ولا يتحدث باسمها. يوضح للناس أن إعلانه بعمولة، ويلتزم بأنظمة الإعلان في المملكة العربية السعودية وبأي ترخيص مطلوب منه.

9. الخصوصية
لا تزوّد زاد سينك المسوّق بأسماء العملاء ولا أرقامهم.

10. الإيقاف والإنهاء
لزاد سينك إيقاف الكوبون أو إنهاء العقد عند المخالفة أو إساءة الاستخدام. تبقى العمولات التي ثبتت قبل الإيقاف مستحقة ما لم تكن ناتجة عن المخالفة.

11. تغيير النسب
عند تغيير النسب يصدر إصدار جديد من هذا العقد، ويسري على الطلبات الجديدة بعد موافقة المسوّق عليه.
TEXT;
};
