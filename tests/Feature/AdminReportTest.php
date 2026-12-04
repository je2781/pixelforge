<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\PixelforgeFixtures;
use Tests\TestCase;

class AdminReportTest extends TestCase
{
    use PixelforgeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPixelforge();
        config(['pixelforge.admin_emails' => ['ops@example.com']]);
    }

    public function test_only_operators_can_see_it(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/report')->assertForbidden();
    }

    public function test_it_reports_spend_cost_and_profit_by_completion_day_against_pixelforge_usage(): void
    {
        $generation = $this->acceptedGeneration();
        $this->sendWebhook($this->remote($generation, 'succeeded'))->assertOk();

        Http::fake(['pixelforge.test/v1/usage*' => Http::response([
            'object' => 'usage',
            'data' => [
                ['date' => '2026-11-03', 'generations' => 0, 'cost_usd' => '0.000000000'],
                ['date' => '2026-11-04', 'generations' => 1, 'cost_usd' => '0.305510000'],
            ],
            'total' => ['generations' => 1, 'cost_usd' => '0.305510000'],
        ])]);

        $admin = User::factory()->create(['email' => 'ops@example.com']);

        $this->actingAs($admin)
            ->get('/admin/report?from=2026-11-03&to=2026-11-04')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Report')
                ->where('totals.provider_nano', 305_510_000)
                ->where('totals.charged_nano', 381_887_500)
                ->where('totals.profit_nano', 76_377_500)
                ->where('totals.pixelforge_nano', 305_510_000)
                ->where('days.0.date', '2026-11-04')
                ->where('days.0.provider_nano', 305_510_000)
                ->where('days.0.pixelforge_nano', 305_510_000)
                ->where('users.0.user.id', $generation->user_id)
            );
    }
}
