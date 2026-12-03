<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner accounts (a shop that sells productive families' products on consignment)
 * and two coupon systems that never share a table with any other coupon:
 *  - partner subscription coupons: owned by ZAD Sync admins, priced on the partner plan only;
 *  - partner store coupons: created by a partner for its own store, usable only after admin approval.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('productive_family_id')->unique()->constrained('productive_families')->cascadeOnDelete();
            $table->string('legal_name', 160);
            $table->string('unified_number', 20)->nullable();
            $table->string('signatory_name', 120)->nullable();
            // pending_contract → pending_payment → active ; suspended by admins only.
            $table->string('status', 30)->default('pending_contract')->index();
            // Set per partner by ZAD Sync admins; never by the partner. Null = plan default.
            $table->decimal('zad_commission_rate', 5, 2)->nullable();
            // The partner's own commission on its families' products (used to cap store coupons).
            $table->decimal('partner_commission_rate', 5, 2)->nullable();
            $table->timestamp('subscription_ends_at')->nullable();
            $table->timestamp('first_paid_at')->nullable();
            $table->string('suspended_reason', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('partner_subscription_coupons', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('discount_type', 20); // percentage | fixed
            $table->decimal('discount_value', 10, 2);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('per_partner_limit')->default(1);
            $table->string('audience', 20)->default('all'); // all | selected | new_only
            $table->json('partner_ids')->nullable();
            $table->string('applies_to', 20)->default('any'); // any | first | renewal
            $table->json('duration_days')->nullable(); // accepted subscription cycles; empty = all
            $table->boolean('combinable_with_offer')->default(true);
            $table->boolean('recurring')->default(false); // keeps applying on renewals
            $table->string('status', 20)->default('active')->index(); // active | inactive | archived
            $table->unsignedInteger('redeemed_count')->default(0);
            $table->unsignedBigInteger('discount_total_halalas')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('partner_subscription_coupon_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('coupon_id')->constrained('partner_subscription_coupons')->cascadeOnDelete();
            // One redemption per purchase: a repeated payment notice can never count twice.
            $table->foreignId('purchase_id')->unique()->constrained('family_store_purchases')->cascadeOnDelete();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->unsignedBigInteger('discount_halalas');
            $table->string('status', 20)->index(); // reserved | redeemed | released
            $table->timestamps();
            $table->index(['coupon_id', 'status']);
        });

        Schema::create('partner_store_coupons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_account_id')->constrained('partner_accounts')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 120);
            $table->string('discount_type', 20); // percentage | fixed
            $table->decimal('discount_value', 10, 2);
            $table->json('product_ids')->nullable();
            $table->json('category_ids')->nullable();
            $table->unsignedBigInteger('min_order_halalas')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('per_customer_limit')->default(1);
            // draft | pending_review | changes_requested | awaiting_partner_consent | approved | rejected | suspended | archived
            $table->string('status', 30)->default('draft')->index();
            $table->text('review_reason')->nullable();
            $table->json('pending_admin_changes')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->unsignedBigInteger('sales_total_halalas')->default(0);
            $table->unsignedBigInteger('discount_total_halalas')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('expiry_notified_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'code']);
        });

        Schema::create('partner_store_coupon_usages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('coupon_id')->constrained('partner_store_coupons')->cascadeOnDelete();
            $table->string('order_ref', 80);
            $table->string('customer_key', 80)->index();
            $table->unsignedBigInteger('subtotal_halalas');
            $table->unsignedBigInteger('discount_halalas');
            $table->string('status', 20)->index(); // reserved | redeemed | released
            $table->timestamps();
            // A repeated payment notice for the same order can never record a second use.
            $table->unique(['coupon_id', 'order_ref']);
        });

        Schema::create('partner_coupon_audits', function (Blueprint $table): void {
            $table->id();
            $table->string('coupon_type', 20)->index(); // subscription | store
            $table->unsignedBigInteger('coupon_id')->index();
            $table->foreignId('partner_account_id')->nullable()->constrained('partner_accounts')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_role', 30);
            $table->string('action', 40);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('reason')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->timestamps();
        });

        Schema::table('family_store_purchases', function (Blueprint $table): void {
            // Partner plan purchases point at the partner coupon table, never the family one.
            $table->unsignedBigInteger('partner_coupon_id')->nullable();
        });

        $now = now();
        if (! DB::table('family_store_plans')->where('code', 'partner')->exists()) {
            DB::table('family_store_plans')->insert([
                'code' => 'partner',
                'name' => 'باقة الشريك',
                'description' => 'حساب شريك بهويتك، وأسر وفروع، وكاشير، ومتجر في سوق زاد سينك.',
                'price' => 179,
                'duration_days' => 30,
                'features' => json_encode([], JSON_UNESCAPED_UNICODE),
                'capabilities' => json_encode(['default_zad_commission_rate' => 6], JSON_UNESCAPED_UNICODE),
                'sort_order' => 90,
                'is_visible' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $templates = [
            'partner_store_coupon_submitted' => ['كوبون متجر بانتظار المراجعة', 'أرسل شريك كوبوناً لمتجره ويحتاج مراجعتك.'],
            'partner_store_coupon_resubmitted' => ['كوبون متجر أُعيد للمراجعة', 'عدّل شريك كوبوناً وأعاده للمراجعة.'],
            'partner_store_coupon_approved' => ['تم اعتماد كوبون متجرك', 'تم اعتماد كوبون متجرك بنجاح.'],
            'partner_store_coupon_rejected' => ['لم يتم اعتماد الكوبون', 'لم يتم اعتماد الكوبون. يرجى مراجعة سبب الرفض وإعادة إرساله.'],
            'partner_store_coupon_changes_requested' => ['مطلوب تعديل الكوبون', 'طلبت إدارة زاد سينك تعديل كوبون متجرك. اطلع على السبب وأعد إرساله.'],
            'partner_store_coupon_edited' => ['تم تعديل كوبون متجرك', 'تمت مراجعة كوبون متجرك وتعديله من إدارة زاد سينك. يمكنك الاطلاع على التفاصيل.'],
            'partner_store_coupon_consent' => ['تعديل يحتاج موافقتك', 'عدّلت إدارة زاد سينك كوبون متجرك بخصم أكبر. وافق على التعديل قبل التفعيل.'],
            'partner_store_coupon_suspended' => ['تم إيقاف كوبون متجرك', 'أوقفت إدارة زاد سينك كوبون متجرك.'],
            'partner_store_coupon_reactivated' => ['تمت إعادة تفعيل كوبون متجرك', 'أعادت إدارة زاد سينك تفعيل كوبون متجرك.'],
            'partner_store_coupon_expiring' => ['كوبون متجرك قرب ينتهي', 'باقي أقل من يومين على انتهاء كوبون متجرك.'],
            'partner_store_coupon_expired' => ['انتهى كوبون متجرك', 'انتهت صلاحية كوبون متجرك.'],
        ];
        foreach ($templates as $key => [$title, $body]) {
            if (! DB::table('notification_templates')->where('key', $key)->where('locale', 'ar')->exists()) {
                DB::table('notification_templates')->insert([
                    'key' => $key, 'type' => 'transactional', 'locale' => 'ar',
                    'title' => $title, 'body' => $body, 'default_channel' => 'in_app',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        if (Schema::hasTable('role_portal_records')
            && ! DB::table('role_portal_records')->where('role', 'partner')->where('module', 'contract')->exists()) {
            // Draft: an admin reviews it (with a lawyer) and publishes it from «نماذج العقود».
            DB::table('role_portal_records')->insert([
                'reference' => 'CONTRACT-PARTNER-DEFAULT-V1',
                'role' => 'partner',
                'module' => 'contract',
                'title' => 'عقد ترخيص وتشغيل تقني بين زاد سينك والشريك',
                'status' => 'draft',
                'version' => 1,
                'content' => self::PARTNER_CONTRACT,
                'payload' => json_encode(['seal_label' => 'ZADSYNC PLATFORM'], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('family_store_purchases', function (Blueprint $table): void {
            $table->dropColumn('partner_coupon_id');
        });
        Schema::dropIfExists('partner_coupon_audits');
        Schema::dropIfExists('partner_store_coupon_usages');
        Schema::dropIfExists('partner_store_coupons');
        Schema::dropIfExists('partner_subscription_coupon_redemptions');
        Schema::dropIfExists('partner_subscription_coupons');
        Schema::dropIfExists('partner_accounts');
    }

    private const PARTNER_CONTRACT = <<<'TEXT'
بسم الله الرحمن الرحيم

تمهيد
ينظم هذا العقد ترخيص وتشغيل نظام زاد سينك التقني للشريك (المنشأة التي تبيع منتجات الأسر المنتجة بالوكالة) بهويته الخاصة. ويعد التمهيد والبيانات والسياسات المنشورة في حساب الشريك جزءًا مكملًا للعقد.

1. محل العقد
تمنح المنصة الشريك ترخيصًا غير حصري وغير قابل للتنازل لاستخدام النظام طوال مدة العقد مقابل الاشتراك والعمولة. ولا يعد هذا العقد شراكة في رأس المال أو الأرباح، ولا يجعل أي طرف وكيلًا عن الآخر.

2. استقلال كيان الشريك وعدم التواصل مع أسره
أسر الشريك وعملاؤه وفروعه وموظفوه تابعون للشريك وحده. وتلتزم المنصة طوال مدة العقد واثني عشر شهرًا بعده بألا تتواصل مع أسر الشريك مباشرة أو تدعوهم إلى السوق، وألا تستخدم بياناتهم لغير تشغيل حساب الشريك، وألا تظهر اسمها في بوابة الأسر أو فواتير الشريك. ويستثنى ما يطلبه الشريك كتابة، والدعم الفني الذي تطلبه الأسرة عن طريق الشريك، وما يفرضه نظام، وتسجيل أسرة في السوق من تلقاء نفسها دون دعوة من المنصة.

3. الهوية والظهور
يعمل النظام بهوية الشريك كاملة، ويقتصر ظهور المنصة على سطر «تم التطوير بواسطة» في التذييل. ويظهر متجر الشريك في سوق زاد سينك باسمه، دون أسماء أسره.

4. علاقة الشريك بأسره
الشريك وحده الطرف المتعاقد مع أسره، والمسؤول عن عقود الوكالة والعمولات واستلام البضاعة والتسويات وصرف المستحقات. والمنصة ليست طرفًا في هذه العلاقة ولا تحتفظ بأموال الأسر، ويعوض الشريك المنصة عن أي مطالبة ناتجة عنها.

5. التزامات الشريك النظامية
يلتزم الشريك بسريان سجله وتراخيصه، والتحقق من هويات أسره ووثائقهم، وسلامة المنتجات، وأنظمة حماية المستهلك، والتزاماته في الزكاة والضريبة. ولا يجوز استخدام النظام لإخفاء مبيعات أو فواتير، وللمنصة إيقاف الحساب فورًا إذا ثبت ذلك.

6. المقابل المالي
اشتراك باقة الشريك حسب السعر المعلن في حسابه وقت الاشتراك، وعمولة المنصة على الطلبات الأونلاين فقط حسب النسبة المحددة لحساب الشريك، تحسب قبل الخصومات والكوبونات وتستقطع من عمولة الشريك. ولا عمولة على مبيعات الكاشير داخل المحل، ورسوم بوابة الدفع تتحملها المنصة. ويحق للمنصة تعديل الاشتراك أو العمولة بإشعار قبل ثلاثين يومًا دون أثر رجعي، وللشريك الإنهاء إن لم يقبل.

7. الكوبونات
يتحمل الشريك خصم كوبونات متجره من هامشه، ولا تعمل إلا بعد اعتماد المنصة، ولا تمس عمولة المنصة ولا نصيب الأسرة.

8. البيانات الشخصية
الشريك جهة التحكم في بيانات أسره وعملائه وموظفيه، والمنصة تعالجها نيابة عنه وفق نظام حماية البيانات الشخصية، ولا تبيعها ولا تستخدمها لأغراضها، وتشفر أرقام الهويات، وتبلغ الشريك خلال اثنتين وسبعين ساعة من علمها بأي تسرب.

9. الحفظ والأرشيف
تجهز المنصة ملفًا شهريًا شاملًا لمستندات الشريك، ويلتزم الشريك بتنزيله، ويحق للمنصة حذف ملفات الشهر بعد سبعة أيام من تنزيله، ويبقى الشريك مسؤولًا عن حفظ سجلاته النظامية.

10. السرية والملكية الفكرية
يلتزم الطرفان بسرية المعلومات التجارية والفنية طوال العقد وسنتين بعده. والنظام ملك المنصة، وبيانات الشريك ملكه.

11. حدود المسؤولية
تبذل المنصة العناية المعقولة لاستمرار الخدمة، ولا تتجاوز مسؤوليتها ما دفعه الشريك من اشتراكات خلال آخر ثلاثة أشهر، ولا تشمل الأرباح الفائتة أو الأضرار غير المباشرة.

12. التوقيع والسجلات الإلكترونية
يقر الطرفان بحجية التوقيع الإلكتروني والسجلات والتاريخ الصادر من الخادم وبصمة المستند.

13. المدة والإنهاء
مدة العقد سنة تتجدد تلقائيًا، ولأي طرف الإنهاء بإشعار قبل ثلاثين يومًا، أو فورًا عند إخلال جسيم لم يصحح خلال عشرة أيام. وبعد الإنهاء تتيح المنصة تصدير بيانات الشريك خلال ثلاثين يومًا ثم تحذفها.

14. القانون والنزاعات
يخضع العقد لأنظمة المملكة العربية السعودية، وتسوى النزاعات وديًا ثم أمام الجهة المختصة نظامًا.

أقر بأنني قرأت البنود وفهمتها، وأن توقيعي الإلكتروني يمثل موافقتي على نسخة العقد ورقم إصدارها الظاهرين في المستند.
TEXT;
};
