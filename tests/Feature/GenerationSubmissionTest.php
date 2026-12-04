<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PixelforgeFixtures;
use Tests\TestCase;

class GenerationSubmissionTest extends TestCase
{
    use PixelforgeFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPixelforge();
    }

    public function test_the_page_shows_history_and_current_pricing(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing())]);
        $generation = $this->acceptedGeneration();

        $this->actingAs($generation->user)
            ->get('/generations')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Generations/Index')
                ->where('generations.data.0.id', $generation->id)
                ->where('pricing.rates', self::RATES)
                ->where('markupPercent', 25)
            );
    }

    public function test_submitting_holds_the_worst_case_and_queues_the_job(): void
    {
        Queue::fake();
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing())]);
        $user = User::factory()->create();
        app(CreditLedger::class)->purchase($user, Money::fromDollars(1));

        $this->actingAs($user)->post('/generations', [
            'prompt' => str_repeat('a', 400),
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
        ])->assertRedirect('/generations');

        $generation = Generation::sole();
        $this->assertSame(GenerationStatus::Pending, $generation->status);
        // The docs' worked maximum, $0.373875, plus 25%.
        $this->assertSame(Money::withMarkup(373_875_000, 25), $generation->max_cost_nano);
        $this->assertSame(Money::fromDollars(1) - $generation->max_cost_nano, $user->fresh()->balance_nano);
        Queue::assertPushed(SubmitGeneration::class);
    }

    public function test_the_job_can_be_pushed_onto_a_real_queue(): void
    {
        config(['queue.default' => 'database']);
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing())]);
        $user = User::factory()->create();
        app(CreditLedger::class)->purchase($user, Money::fromDollars(1));

        $this->actingAs($user)
            ->post('/generations', ['prompt' => 'A cat', 'size' => '1024x1024', 'quality' => 'low'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_it_refuses_when_the_user_cannot_afford_the_worst_case(): void
    {
        Queue::fake();
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricing())]);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post('/generations', ['prompt' => 'A cat', 'size' => '1024x1024', 'quality' => 'high'])
            ->assertSessionHasErrors('balance');

        $this->assertSame(0, Generation::count());
        Queue::assertNothingPushed();
    }

    public function test_it_validates_like_pixelforge(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/generations', [
            'prompt' => str_repeat('a', 4001),
            'size' => '512x512',
            'quality' => 'ultra',
            'reference_images' => ['ftp://example.com/a.png', 'b', 'c', 'd', 'e'],
        ])->assertSessionHasErrors(['prompt', 'size', 'quality', 'reference_images']);
    }

    public function test_the_job_sends_only_known_parameters_with_an_idempotency_key(): void
    {
        $generation = $this->acceptedGeneration(['status' => GenerationStatus::Pending, 'pixelforge_id' => null]);
        Http::fake(['pixelforge.test/v1/generations' => Http::response($this->remote($generation, 'queued', ['id' => 'gen_new']), 202)]);

        $this->runJob($generation);

        Http::assertSent(fn (Request $request) => $request->header('Idempotency-Key')[0] === $generation->idempotency_key
            && array_keys($request->data()) === ['prompt', 'size', 'quality', 'reference_images', 'metadata']
            && $request->data()['metadata'] === ['generation_id' => (string) $generation->id]);

        $generation->refresh();
        $this->assertSame('gen_new', $generation->pixelforge_id);
        $this->assertSame(GenerationStatus::Queued, $generation->status);
        $this->assertSame(self::RATES, $generation->rates);
    }

    public function test_overloads_are_retried_after_retry_after(): void
    {
        $generation = $this->acceptedGeneration(['status' => GenerationStatus::Pending, 'pixelforge_id' => null]);
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'api_error', 'code' => 'overloaded', 'message' => 'Overloaded.']], 503, ['Retry-After' => '2'],
        )]);

        $job = $this->runJob($generation);

        $job->assertReleased();
        $generation->refresh();
        $this->assertSame(GenerationStatus::Pending, $generation->status);
        $this->assertSame('overloaded', $generation->last_submit_error);
        $this->assertSame(1, $generation->submit_errors);
    }

    public function test_the_concurrency_limit_waits_without_using_up_error_retries(): void
    {
        $generation = $this->acceptedGeneration(['status' => GenerationStatus::Pending, 'pixelforge_id' => null, 'submit_errors' => 5]);
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'rate_limit_error', 'code' => 'concurrency_limit_exceeded', 'message' => 'Too many.']], 429, ['Retry-After' => '5'],
        )]);

        $this->runJob($generation)->assertReleased();

        $this->assertSame(GenerationStatus::Pending, $generation->fresh()->status);
    }

    public function test_it_gives_up_after_repeated_overloads_without_charging(): void
    {
        $generation = $this->acceptedGeneration(['status' => GenerationStatus::Pending, 'pixelforge_id' => null, 'submit_errors' => 5]);
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'api_error', 'code' => 'overloaded', 'message' => 'Overloaded.']], 503, ['Retry-After' => '2'],
        )]);

        $this->runJob($generation)->assertNotReleased();

        $generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertSame(0, $generation->charged_nano);
        $this->assertSame(Money::fromDollars(10), $generation->user->fresh()->balance_nano);
    }

    public function test_a_content_policy_rejection_fails_immediately_and_is_free(): void
    {
        $generation = $this->acceptedGeneration(['status' => GenerationStatus::Pending, 'pixelforge_id' => null]);
        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            ['error' => ['type' => 'invalid_request_error', 'code' => 'content_policy_violation', 'message' => 'Rejected.']], 400,
        )]);

        $this->runJob($generation)->assertNotReleased();

        $generation->refresh();
        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertSame('content_policy_violation', $generation->error_code);
        $this->assertSame(Money::fromDollars(10), $generation->user->fresh()->balance_nano);
        $this->assertSame(0, $generation->creditTransactions()->where('type', CreditTransaction::CHARGE)->count());
    }

    public function test_the_job_does_nothing_if_a_webhook_already_moved_it_on(): void
    {
        Http::fake();
        $generation = $this->acceptedGeneration(['status' => GenerationStatus::Processing]);

        $this->runJob($generation);

        Http::assertNothingSent();
    }

    private function runJob(Generation $generation): SubmitGeneration
    {
        $job = (new SubmitGeneration($generation))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }
}
