<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerAgencySignature;
use App\Models\PartnerAgencyTemplate;
use App\Models\PartnerFamily;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Agency contracts (وكالة بالعمولة): the partner sells a family's products in its name and on its behalf.
 * One editable draft per partner; publishing makes a new version that every active family signs.
 * Signed copies are frozen snapshots; a partner can revoke one with a reason, never edit or delete it.
 */
class PartnerAgencyService
{
    public const DEFAULT_TITLE = 'عقد وكالة بالعمولة لبيع منتجات أسرة منتجة';

    public const DEFAULT_BODY = <<<'TXT'
الطرف الأول (الوكيل): {partner_name}، سجل/رقم موحد {partner_unified_number}، ويمثله {partner_representative} بصفته {partner_representative_title}.
الطرف الثاني (الموكِّل): {family_owner_name}، صاحبة «{family_store_name}»، هوية رقم {family_national_id}، وثيقة العمل الحر {family_fl_number}.

1. موضوع العقد: يوكّل الطرف الثاني الطرف الأول في عرض منتجاته وبيعها باسم الطرف الثاني ولحسابه، في فروع الطرف الأول ومتجره الإلكتروني.
2. الملكية: تبقى المنتجات ملكاً للطرف الثاني حتى بيعها، ويتحمّل الطرف الأول حفظها بعد استلامها.
3. السعر: يحدد الطرف الثاني سعر البيع، ولا يغيّره الطرف الأول إلا بموافقته.
4. العمولة: يستحق الطرف الأول عمولة متفق عليها من قيمة كل بيع، تظهر في كشف المبيعات قبل كل تسوية.
5. الفواتير: تصدر فاتورة كل بيع باسم الطرف الثاني بصفته البائع، ويُذكر فيها أن الطرف الأول وكيل بالعمولة بموجب هذا العقد ورقمه.
6. التسوية: يطلب الطرف الثاني تسوية مستحقاته بعد مراجعة كشف المبيعات وتوقيع الإقرار، ويصرفها الطرف الأول خلال المدة المتفق عليها.
7. الجودة والمسؤولية: يتحمّل الطرف الثاني مسؤولية سلامة منتجاته ومطابقتها للأنظمة والاشتراطات الصحية، ويلتزم بتواريخ الصلاحية.
8. المنتجات غير المباعة: يحق للطرف الثاني استرجاع منتجاته غير المباعة، ويبلّغه الطرف الأول بالمنتجات القريبة من انتهاء الصلاحية.
9. البيانات: يحفظ الطرف الأول بيانات الطرف الثاني وهويته لأغراض البيع والفواتير فقط، ولا يشاركها مع غيره إلا بنظام.
10. المدة والإنهاء: يسري العقد من تاريخ التوقيع لمدة سنة تتجدد تلقائياً، ولأي طرف إنهاؤه بإشعار مكتوب قبل 30 يوماً، مع تسوية المستحقات.
11. النظام: يخضع العقد لأنظمة المملكة العربية السعودية، وتختص محاكمها بأي نزاع.
TXT;

    public function draft(PartnerAccount $partner): PartnerAgencyTemplate
    {
        $draft = PartnerAgencyTemplate::query()->where('partner_account_id', $partner->id)->where('status', 'draft')->first();
        if ($draft) {
            return $draft;
        }
        $last = $this->published($partner);

        return PartnerAgencyTemplate::query()->create([
            'partner_account_id' => $partner->id,
            'version' => (int) PartnerAgencyTemplate::query()->where('partner_account_id', $partner->id)->max('version') + 1,
            'title' => $last?->title ?? self::DEFAULT_TITLE,
            'body' => $last?->body ?? self::DEFAULT_BODY,
            'partner_party' => $last?->partner_party ?? [
                'legal_name' => $partner->legal_name,
                'unified_number' => $partner->unified_number,
                'representative_name' => $partner->signatory_name,
                'representative_title' => 'المفوض بالتوقيع',
                'address' => null,
                'phone' => $partner->family?->phone,
            ],
            'stamp' => $last?->stamp,
            // The partner's own logo; starts from its brand logo («هويتي»).
            'logo' => $last?->logo ?? $partner->brand_logo,
            'status' => 'draft',
        ]);
    }

    public function published(PartnerAccount|int $partner): ?PartnerAgencyTemplate
    {
        $id = $partner instanceof PartnerAccount ? $partner->id : $partner;

        return PartnerAgencyTemplate::query()->where('partner_account_id', $id)->where('status', 'published')
            ->orderByDesc('version')->first();
    }

    public function publish(PartnerAccount $partner): PartnerAgencyTemplate
    {
        // First publish with the default text: make the draft from it.
        if ($this->published($partner) === null) {
            $this->draft($partner->loadMissing('family'));
        }

        return DB::transaction(function () use ($partner): PartnerAgencyTemplate {
            $draft = PartnerAgencyTemplate::query()->where('partner_account_id', $partner->id)->where('status', 'draft')
                ->lockForUpdate()->first();
            abort_unless($draft !== null, 409, 'ما فيه مسودة جديدة للنشر.');
            abort_if(blank(data_get($draft->partner_party, 'legal_name')), 422, 'اكتب اسم المنشأة في بيانات الوكيل قبل النشر.');
            PartnerAgencyTemplate::query()->where('partner_account_id', $partner->id)->where('status', 'published')
                ->update(['status' => 'archived']);
            $draft->update(['status' => 'published', 'published_at' => now()]);
            app(PartnerFamilyNotifier::class)->sendMany(
                \App\Models\PartnerFamily::query()->where('partner_account_id', $partner->id)->where('status', 'active')->pluck('id'),
                'contract_published', 'عندك عقد وكالة جديد', 'العقد في «عقدي»، وبعد القراءة والتوقيع يقدر الشريك يبيع منتجاتك.'
            );

            return $draft;
        });
    }

    /** The text with both parties filled in, as the family reads it and as it is frozen at signing. */
    public function render(PartnerAgencyTemplate $template, ?PartnerFamily $family): string
    {
        $party = (array) $template->partner_party;
        $value = fn ($v) => filled($v) ? (string) $v : '—';

        return strtr($template->body, [
            '{partner_name}' => $value($party['legal_name'] ?? null),
            '{partner_unified_number}' => $value($party['unified_number'] ?? null),
            '{partner_representative}' => $value($party['representative_name'] ?? null),
            '{partner_representative_title}' => $value($party['representative_title'] ?? null),
            '{family_owner_name}' => $value($family?->owner_name),
            '{family_store_name}' => $value($family?->store_name),
            '{family_national_id}' => $family ? '******'.$family->national_id_last4 : '—',
            '{family_fl_number}' => $value($family?->fl_number),
        ]);
    }

    public function sign(PartnerFamily $family, string $signature, ?string $ip): PartnerAgencySignature
    {
        abort_unless($family->status === 'active', 403, 'العقد يتوقّع بعد ما يفعّل الشريك حسابك.');
        $template = $this->published($family->partner_account_id);
        abort_unless($template !== null, 404, 'الشريك ما نشر عقد الوكالة للحين.');
        if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]{100,}$#', $signature) || strlen($signature) > 400_000) {
            throw ValidationException::withMessages(['signature' => ['التوقيع غير صالح. وقّع مرة ثانية.']]);
        }

        return DB::transaction(function () use ($family, $template, $signature, $ip): PartnerAgencySignature {
            $existing = PartnerAgencySignature::query()->where('partner_family_id', $family->id)
                ->where('partner_agency_template_id', $template->id)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            return PartnerAgencySignature::query()->create([
                'partner_account_id' => $family->partner_account_id,
                'partner_family_id' => $family->id,
                'partner_agency_template_id' => $template->id,
                'version' => $template->version,
                'contract_number' => sprintf('AG-%d-%d-%d', $family->partner_account_id, $family->id, $template->version),
                'title' => $template->title,
                'body' => $this->render($template, $family),
                'partner_party' => $template->partner_party,
                'family_party' => [
                    'owner_name' => $family->owner_name, 'store_name' => $family->store_name,
                    'national_id_masked' => '******'.$family->national_id_last4,
                    'fl_number' => $family->fl_number, 'phone' => $family->phone,
                ],
                'stamp' => $template->stamp,
                'logo' => $template->logo,
                'signature' => $signature,
                'signed_at' => now(),
                'ip' => $ip,
                'status' => 'signed',
            ]);
        });
    }

    public function revoke(PartnerAccount $partner, int $id, string $reason): PartnerAgencySignature
    {
        $row = PartnerAgencySignature::query()->whereKey($id)->where('partner_account_id', $partner->id)->firstOrFail();
        abort_if($row->status === 'revoked', 409, 'العقد ملغى من قبل.');
        $row->update(['status' => 'revoked', 'revoked_at' => now(), 'revoke_reason' => trim($reason)]);

        return $row;
    }

    public function templatePayload(?PartnerAgencyTemplate $t): ?array
    {
        return $t ? [
            'id' => $t->id, 'version' => $t->version, 'title' => $t->title, 'body' => $t->body,
            'partner_party' => $t->partner_party, 'stamp' => $t->stamp, 'logo' => $t->logo, 'status' => $t->status,
            'published_at' => $t->published_at?->toIso8601String(),
        ] : null;
    }

    public function signaturePayload(PartnerAgencySignature $s, bool $full = false): array
    {
        return [
            'id' => $s->id, 'contract_number' => $s->contract_number, 'version' => $s->version,
            'title' => $s->title, 'family_party' => $s->family_party, 'status' => $s->status,
            'signed_at' => $s->signed_at?->toIso8601String(), 'revoked_at' => $s->revoked_at?->toIso8601String(),
            'revoke_reason' => $s->revoke_reason,
        ] + ($full ? [
            'body' => $s->body, 'partner_party' => $s->partner_party, 'stamp' => $s->stamp, 'logo' => $s->logo,
            'signature' => $s->signature,
        ] : []);
    }
}
