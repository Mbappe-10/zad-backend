<?php

namespace Tests\Feature\Api;

use App\Models\JobApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class JobApplicationTest extends TestCase
{
    use RefreshDatabase;

    private function apply(array $overrides = [])
    {
        return $this->postJson('/api/public/job-applications', array_merge([
            'kind' => 'influencer',
            'name' => 'نورة',
            'phone' => '0551 234 567',
            'email' => 'noura@example.com',
            'area' => 'المبيعات والشراكات',
            'city' => 'مكة',
            'tiktok' => '@noura.cooks',
            'message' => 'عندي حساب طبخ 40 ألف متابع.',
        ], $overrides));
    }

    public function test_the_profile_form_saves_an_application_once_per_phone(): void
    {
        $this->apply()->assertCreated();
        $this->apply(['message' => 'تحديث'])->assertCreated();

        $this->assertDatabaseCount('job_applications', 1);
        $this->assertDatabaseHas('job_applications', ['phone' => '0551234567', 'kind' => 'influencer', 'message' => 'تحديث', 'status' => 'new']);
    }

    public function test_other_area_needs_its_own_words_and_bots_are_dropped(): void
    {
        $this->apply(['area' => 'أخرى'])->assertUnprocessable()->assertJsonValidationErrors('area_other');
        $this->apply(['area' => 'التسويق'])->assertUnprocessable()->assertJsonValidationErrors('area');
        $this->apply(['area' => 'أخرى', 'area_other' => 'تصوير منتجات'])->assertCreated();

        $this->apply(['phone' => '0559999999', 'website' => 'http://spam'])->assertCreated();
        $this->assertDatabaseMissing('job_applications', ['phone' => '0559999999']);
    }

    public function test_creators_give_usernames_and_agencies_their_company(): void
    {
        $this->apply(['tiktok' => null])->assertUnprocessable()->assertJsonValidationErrors('tiktok');
        $this->apply(['tiktok' => null, 'instagram' => 'https://instagram.com/noura_cooks/'])->assertCreated();
        $this->assertDatabaseHas('job_applications', ['instagram' => 'noura_cooks']);

        $this->apply(['kind' => 'agency', 'phone' => '0502222222', 'area' => null])->assertUnprocessable()->assertJsonValidationErrors('company');
        $this->apply(['kind' => 'agency', 'phone' => '0502222222', 'area' => null, 'company' => 'وكالة لمعة'])->assertCreated();
        $this->apply(['kind' => 'job', 'phone' => '0503333333', 'area' => null])->assertUnprocessable()->assertJsonValidationErrors('area');
    }

    public function test_hr_sees_and_filters_applicants(): void
    {
        $this->apply()->assertCreated();
        $this->apply(['kind' => 'job', 'phone' => '0501111111', 'name' => 'سالم', 'email' => 'salem@example.com', 'area' => 'التقنية والمنتج'])->assertCreated();

        $this->getJson('/api/job-applications')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(['is_platform_owner' => true]));
        $this->getJson('/api/job-applications')->assertOk()->assertJsonPath('counts.all', 2)->assertJsonPath('counts.new', 2);
        $this->getJson('/api/job-applications?kind=job')->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.data.0.name', 'سالم');
        $this->getJson('/api/job-applications?search=noura')->assertOk()->assertJsonPath('data.total', 1);

        $id = JobApplication::query()->where('kind', 'job')->value('id');
        $this->patchJson('/api/job-applications/'.$id, ['status' => 'contacted'])->assertOk()->assertJsonPath('data.status', 'contacted');
        $this->assertArrayNotHasKey('ip_hash', $this->getJson('/api/job-applications')->json('data.data.0'));
    }
}
