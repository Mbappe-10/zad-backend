<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PartnerOnlineFixture;
use Tests\TestCase;

class PartnerSupportTicketTest extends TestCase
{
    use PartnerOnlineFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPartnerFixture();
    }

    public function test_partner_owner_opens_a_support_ticket_like_the_partner_dashboard(): void
    {
        $r = $this->par()->postJson('/api/v1/app/support/tickets', [
            'subject' => 'مشكلة في الكاشير', 'details' => 'الكاشير ما يطبع الفاتورة', 'module' => 'support',
            'requester_type' => 'family', 'priority' => 'medium', 'phone' => null,
        ]);
        fwrite(STDERR, "SUPPORT-DIAG ".$r->getStatusCode().' '.substr((string) $r->getContent(), 0, 1500)."\n");
        $r->assertCreated();
        $this->par()->getJson('/api/v1/app/support/tickets')->assertOk();
        $this->assertNotSame('', (string) $this->par()->getJson('/api/v1/app/partner/me')->assertOk()->json('data.support_whatsapp'));
    }

    public function test_partner_owner_picks_one_of_eight_dashboard_themes(): void
    {
        $this->assertSame('navy', $this->par()->getJson('/api/v1/app/partner/me')->json('data.dashboard_theme'));
        $this->par()->putJson('/api/v1/app/partner/dashboard-theme', ['theme' => 'rose'])->assertOk();
        $this->assertSame('rose', $this->par()->getJson('/api/v1/app/partner/me')->json('data.dashboard_theme'));
        $this->par()->putJson('/api/v1/app/partner/dashboard-theme', ['theme' => 'neon'])->assertStatus(422);
    }
}
