<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Models\CreditTransaction;
use App\Models\WebhookEvent;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PixelforgeFixtures;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use PixelforgeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPixelforge();
    }

    public function test_it_rejects_a_bad_signature(): void
    {
        $generation = $this->acceptedGeneration();

        $this->sendWebhook($this->remote($generation, 'succeeded'), secret: 'whsec_wrong')->assertStatus(400);

        $this->assertSame(GenerationStatus::Queued, $generation->fresh()->status);
        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_it_rejects_an_old_timestamp(): void
    {
        $generation = $this->acceptedGeneration();

        $this->sendWebhook($this->remote($generation, 'succeeded'), timestamp: time() - 301)->assertStatus(400);

        $this->assertSame(GenerationStatus::Queued, $generation->fresh()->status);
    }

    public function test_success_records_the_exact_cost_with_markup(): void
    {
        $generation = $this->acceptedGeneration();

        $this->sendWebhook($this->remote($generation, 'succeeded'))->assertOk();

        $generation->refresh();
        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame('0.305510000', Money::toDecimal($generation->provider_cost_nano));
        $this->assertSame('0.381887500', Money::toDecimal($generation->charged_nano));
        $this->assertSame('2026-11-04', $generation->billed_on->toDateString());
        $this->assertNotNull($generation->image_url);

        // $10 bought, hold returned, exact charge taken.
        $this->assertSame(Money::fromDollars(10) - 381_887_500, $generation->user->fresh()->balance_nano);
    }

    public function test_the_same_event_delivered_twice_is_recorded_once(): void
    {
        $generation = $this->acceptedGeneration();
        $remote = $this->remote($generation, 'succeeded');

        $this->sendWebhook($remote, 'evt_same')->assertOk();
        $this->sendWebhook($remote, 'evt_same')->assertOk()->assertJson(['duplicate' => true]);

        $this->assertSame(1, WebhookEvent::count());
        $this->assertSame(1, $generation->creditTransactions()->where('type', CreditTransaction::CHARGE)->count());
        $this->assertSame(Money::fromDollars(10) - 381_887_500, $generation->user->fresh()->balance_nano);
    }

    public function test_a_second_success_event_with_a_new_id_does_not_charge_again(): void
    {
        $generation = $this->acceptedGeneration();

        $this->sendWebhook($this->remote($generation, 'succeeded'), 'evt_1')->assertOk();
        $this->sendWebhook($this->remote($generation, 'succeeded'), 'evt_2')->assertOk();

        $this->assertSame(1, $generation->creditTransactions()->where('type', CreditTransaction::CHARGE)->count());
        $this->assertSame(1, $generation->creditTransactions()->where('type', CreditTransaction::RELEASE)->count());
    }

    public function test_a_late_processing_event_does_not_move_a_finished_generation_back(): void
    {
        $generation = $this->acceptedGeneration();

        $this->sendWebhook($this->remote($generation, 'succeeded'))->assertOk();
        $this->sendWebhook($this->remote($generation, 'processing'))->assertOk();

        $this->assertSame(GenerationStatus::Succeeded, $generation->fresh()->status);
    }

    public function test_a_late_failure_does_not_override_success(): void
    {
        $generation = $this->acceptedGeneration();

        $this->sendWebhook($this->remote($generation, 'succeeded'))->assertOk();
        $this->sendWebhook($this->remote($generation, 'failed'))->assertOk();

        $generation->refresh();
        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(381_887_500, $generation->charged_nano);
    }

    public function test_failed_generations_are_free_and_return_the_hold(): void
    {
        $generation = $this->acceptedGeneration();
        $this->assertSame(Money::fromDollars(10) - $generation->max_cost_nano, $generation->user->fresh()->balance_nano);

        $this->sendWebhook($this->remote($generation, 'processing'))->assertOk();
        $this->sendWebhook($this->remote($generation, 'failed'))->assertOk();

        $generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertSame(0, $generation->charged_nano);
        $this->assertSame('generation_failed', $generation->error_code);
        $this->assertSame(Money::fromDollars(10), $generation->user->fresh()->balance_nano);
    }

    public function test_a_webhook_that_beats_the_submit_response_is_matched_by_metadata(): void
    {
        $generation = $this->acceptedGeneration(['status' => GenerationStatus::Pending, 'pixelforge_id' => null]);

        $this->sendWebhook($this->remote($generation, 'processing', ['id' => 'gen_early']))->assertOk();

        $generation->refresh();
        $this->assertSame('gen_early', $generation->pixelforge_id);
        $this->assertSame(GenerationStatus::Processing, $generation->status);
    }

    public function test_ping_events_are_acknowledged(): void
    {
        $body = json_encode(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'data' => []]);
        $t = time();

        $this->call('POST', '/webhooks/pixelforge', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', "{$t}.{$body}", self::SECRET),
        ], $body)->assertOk();
    }
}
