<?php

namespace Tests\Concerns;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/** A partner with one approved, contracted family; helpers for products, supply, publishing and orders. */
trait PartnerOnlineFixture
{
    use SignsInPartnerWithGoogle;

    protected static string $SIG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggiVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk';

    protected User $partnerUser;

    protected string $familyToken;

    protected int $familyId;

    protected function bootPartnerFixture(): void
    {
        // Throttles share one counter per IP for the family portal; these flows are tested, not their rate limits.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->registerPartnerViaGoogle('p1@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'store_name' => 'بيت عبير', 'owner_name' => 'عبير',
            'phone' => '0551230001', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $this->partnerUser = User::query()->where('email', 'p1@example.com')->firstOrFail();
        PartnerAccount::query()->firstOrFail()->update(['status' => 'active', 'subscription_ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->partnerUser);
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk();
        $invite = $this->getJson('/api/v1/app/partner/invite')->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->familyToken = $this->postJson('/api/v1/app/partner-family/register', [
            'invite' => $invite, 'owner_name' => 'أم محمد', 'store_name' => 'مطبخ أم محمد', 'phone' => '0559998877',
            'national_id' => '1098765432', 'pin' => '1357', 'pin_confirmation' => '1357', 'consent' => true,
        ])->assertCreated()->json('token');
        $this->familyId = PartnerFamily::query()->value('id');
        Sanctum::actingAs($this->partnerUser);
        $this->postJson("/api/v1/app/partner/families/{$this->familyId}/approve")->assertOk();
        $this->fam()->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::$SIG, 'accepted' => true])->assertOk();
    }

    protected function fam(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->familyToken);
    }

    protected function par(): self
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        Sanctum::actingAs($this->partnerUser);

        return $this;
    }

    protected function product(string $name, float $price, int $qty, ?string $expires = null): int
    {
        $pid = $this->fam()->postJson('/api/v1/app/partner-family/products', ['name' => $name, 'price' => $price])->assertCreated()->json('data.id');
        $s = $this->fam()->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => $qty, 'expires_on' => $expires]]])->json('data');
        $this->par()->postJson("/api/v1/app/partner/supply/{$s['id']}/receive", ['items' => [
            ['id' => $s['items'][0]['id'], 'accepted' => $qty, 'rejected' => 0],
        ]])->assertOk();

        return $pid;
    }

    protected function sell(int $pid, int $qty): void
    {
        $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $pid, 'qty' => $qty]], 'payment_method' => 'cash',
        ])->assertCreated();
    }

    /** Statement → family approval → payout approval → cash payout, so the family can sign its receipt. */
    protected function payOut(int $sid): void
    {
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/approve", ['signature' => self::$SIG, 'accepted' => true])->assertOk();
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/approve", ['pin' => '4821'])->assertOk();
        $due = collect($this->par()->getJson('/api/v1/app/partner/finance/settlements')->json('data'))->firstWhere('id', $sid)['families'][0]['due'];
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/pay", ['family_id' => $this->familyId, 'method' => 'cash', 'amount' => $due])->assertOk();
    }


    /** A second approved family with a signed contract; returns [familyId, token]. */
    protected function secondFamily(): array
    {
        $invite = $this->par()->getJson('/api/v1/app/partner/invite')->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        $token = $this->postJson('/api/v1/app/partner-family/register', [
            'invite' => $invite, 'owner_name' => 'أم خالد', 'store_name' => 'حلويات أم خالد', 'phone' => '0559998866',
            'national_id' => '1098765433', 'pin' => '2468', 'pin_confirmation' => '2468', 'consent' => true,
        ])->assertCreated()->json('token');
        $id = (int) PartnerFamily::query()->latest('id')->value('id');
        $this->par()->postJson("/api/v1/app/partner/families/{$id}/approve")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::$SIG, 'accepted' => true])->assertOk();

        return [$id, $token];
    }

    protected function productFor(string $token, string $name, float $price, int $qty, ?string $expires = null): int
    {
        $this->app['auth']->forgetGuards();
        $pid = $this->withToken($token)->postJson('/api/v1/app/partner-family/products', ['name' => $name, 'price' => $price])->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
        $s = $this->withToken($token)->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => $qty, 'expires_on' => $expires]]])->json('data');
        $this->par()->postJson("/api/v1/app/partner/supply/{$s['id']}/receive", ['items' => [['id' => $s['items'][0]['id'], 'accepted' => $qty, 'rejected' => 0]]])->assertOk();

        return $pid;
    }

    protected function publish(array $ids)
    {
        return $this->par()->postJson('/api/v1/app/partner/online-products/publish', ['ids' => $ids]);
    }

    protected function window(int $familyProductId): Product
    {
        return Product::query()->where('partner_family_product_id', $familyProductId)->firstOrFail();
    }

    protected function store(): Store
    {
        return Store::query()->where('productive_family_id', PartnerAccount::query()->value('productive_family_id'))->firstOrFail();
    }

    /** The customer's checkout, as the order controller does it: order + lines in one transaction. */
    protected function order(array $lines): Order
    {
        return DB::transaction(function () use ($lines) {
            $total = collect($lines)->sum(fn ($l) => (float) $l[0]->price * $l[1]);
            $order = Order::query()->create([
                'number' => 'O-'.strtoupper(bin2hex(random_bytes(4))), 'store_id' => $this->store()->id,
                'status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_UNPAID,
                'subtotal' => $total, 'delivery_fee' => 0, 'discount' => 0, 'tax' => 0, 'total' => $total,
            ]);
            foreach ($lines as [$product, $qty]) {
                OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name_ar,
                    'quantity' => $qty, 'unit_price' => $product->price, 'total' => round((float) $product->price * $qty, 2)]);
            }

            return $order;
        });
    }

    protected function fp(int $id): object
    {
        return DB::table('partner_family_products')->where('id', $id)->first();
    }
}
