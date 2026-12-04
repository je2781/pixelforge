<?php

namespace App\Services;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\CostCalculator;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The single place where a generation's status changes. Webhooks, polling and
 * submission responses all feed Pixelforge's generation object in here, in
 * any order and any number of times, and the result is the same.
 */
class GenerationSync
{
    public function __construct(
        private readonly CostCalculator $costs,
        private readonly CreditLedger $ledger,
    ) {}

    /** @param  array<string, mixed>  $remote  A Pixelforge generation object. */
    public function apply(Generation $generation, array $remote): Generation
    {
        return DB::transaction(function () use ($generation, $remote) {
            $generation = Generation::whereKey($generation->id)->lockForUpdate()->firstOrFail();

            if ($generation->pixelforge_id !== null && $generation->pixelforge_id !== $remote['id']) {
                Log::error('Pixelforge object does not match generation', ['generation' => $generation->id, 'remote' => $remote['id']]);

                return $generation;
            }

            // A webhook can arrive before our POST returns, so link the ids from whichever comes first.
            $generation->pixelforge_id = $remote['id'];
            $generation->rates ??= $remote['rates'] ?? null;
            $generation->synced_at = now();

            $next = GenerationStatus::from($remote['status']);

            if ($generation->status->canMoveTo($next)) {
                match ($next) {
                    GenerationStatus::Pending, GenerationStatus::Queued => null,
                    GenerationStatus::Processing => $generation->started_at = $this->time($remote['started_at'] ?? null),
                    GenerationStatus::Succeeded => $this->succeed($generation, $remote),
                    GenerationStatus::Failed => $this->fail(
                        $generation,
                        $remote['error']['code'] ?? 'generation_failed',
                        $remote['error']['message'] ?? 'The generation failed.',
                        $this->time($remote['completed_at'] ?? null),
                    ),
                };

                $generation->status = $next;
            }

            $generation->save();

            return $generation;
        });
    }

    /** Mark a generation failed on our side, e.g. Pixelforge rejected it or we gave up retrying. */
    public function markFailed(Generation $generation, string $code, string $message): Generation
    {
        return DB::transaction(function () use ($generation, $code, $message) {
            $generation = Generation::whereKey($generation->id)->lockForUpdate()->firstOrFail();

            if ($generation->status->canMoveTo(GenerationStatus::Failed)) {
                $this->fail($generation, $code, $message, now());
                $generation->status = GenerationStatus::Failed;
                $generation->save();
            }

            return $generation;
        });
    }

    /** @param  array<string, mixed>  $remote */
    private function succeed(Generation $generation, array $remote): void
    {
        // Bill at the rates fixed when Pixelforge created the generation, not today's rates.
        $rates = $remote['rates'] ?? $generation->rates;
        $providerCost = $this->costs->cost($remote['usage'], $rates);
        $charge = Money::withMarkup($providerCost, config('pixelforge.markup_percent'));
        $completedAt = $this->time($remote['completed_at'] ?? null) ?? now();

        $generation->fill([
            'rates' => $rates,
            'usage' => $remote['usage'],
            'provider_cost_nano' => $providerCost,
            'charged_nano' => $charge,
            // Pixelforge bills on the UTC day a generation completed.
            'billed_on' => $completedAt->copy()->utc()->toDateString(),
            'image_url' => $remote['image_url'] ?? null,
            'image_url_expires_at' => $this->time($remote['image_url_expires_at'] ?? null),
            'started_at' => $generation->started_at ?? $this->time($remote['started_at'] ?? null),
            'completed_at' => $completedAt,
        ]);

        $this->ledger->settle($generation, $charge);
    }

    private function fail(Generation $generation, string $code, string $message, ?Carbon $completedAt): void
    {
        // Failed generations are never billed.
        $generation->fill([
            'provider_cost_nano' => 0,
            'charged_nano' => 0,
            'error_code' => $code,
            'error_message' => $message,
            'completed_at' => $completedAt ?? now(),
        ]);

        $this->ledger->release($generation);
    }

    private function time(?string $value): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value);
    }
}
