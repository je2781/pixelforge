<?php

namespace App\Jobs;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\GenerationSync;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * Sends a generation to Pixelforge. Temporary errors (rate limits, the
 * concurrency limit, overloads, network failures) are retried with backoff,
 * always with the same Idempotency-Key, so a retry can never create or bill a
 * second generation. Permanent errors fail the generation, which costs nothing.
 */
class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    /** Overloads, server errors and network failures are retried this many times. */
    private const MAX_ERROR_ATTEMPTS = 6;

    public int $timeout = 30;

    public function __construct(public Generation $generation) {}

    public function retryUntil(): DateTimeInterface
    {
        return $this->generation->created_at->addMinutes(config('pixelforge.submit_timeout_minutes'));
    }

    public function handle(PixelforgeClient $client, GenerationSync $sync): void
    {
        $generation = $this->generation->fresh();

        // A webhook may already have moved it on, or it may have been given up on.
        if ($generation->status !== GenerationStatus::Pending) {
            return;
        }

        $generation->increment('submit_attempts');

        try {
            $remote = $client->createGeneration($generation->toPixelforgeRequest(), $generation->idempotency_key);
        } catch (PixelforgeException $e) {
            $this->handleRejection($generation, $sync, $e);

            return;
        } catch (ConnectionException $e) {
            // We can't tell whether Pixelforge received it; the idempotency key makes retrying safe.
            $this->retryOrGiveUp($generation, $sync, 'network_error', 'could not reach Pixelforge', null, countsAsError: true);

            return;
        }

        $sync->apply($generation, $remote);
    }

    public function failed(?Throwable $exception): void
    {
        app(GenerationSync::class)->markFailed(
            $this->generation,
            'submission_failed',
            'We could not submit this generation to Pixelforge. You were not charged.',
        );
    }

    private function handleRejection(Generation $generation, GenerationSync $sync, PixelforgeException $e): void
    {
        if (! $e->isRetryable()) {
            $sync->markFailed($generation, $e->errorCode, $e->userMessage().' You were not charged.');

            return;
        }

        // Waiting for one of our own generations to finish is normal, not an error.
        $countsAsError = $e->errorCode !== 'concurrency_limit_exceeded';

        $this->retryOrGiveUp($generation, $sync, $e->errorCode, $e->getMessage(), $e->retryAfter, $countsAsError);
    }

    private function retryOrGiveUp(Generation $generation, GenerationSync $sync, string $code, string $message, ?int $retryAfter, bool $countsAsError): void
    {
        $generation->last_submit_error = $code;

        if ($countsAsError) {
            $generation->submit_errors++;
        }

        $generation->save();

        if ($generation->submit_errors >= self::MAX_ERROR_ATTEMPTS) {
            $sync->markFailed($generation, $code, "Pixelforge is having trouble right now ({$message}) and we gave up after {$generation->submit_errors} attempts. You were not charged.");

            return;
        }

        $this->release($this->retryDelay($generation->submit_attempts, $retryAfter));
    }

    /** Honour Retry-After, back off exponentially up to a minute, and add jitter so retries don't stampede. */
    private function retryDelay(int $attempt, ?int $retryAfter): int
    {
        $exponential = min(60, 2 ** min($attempt, 6));

        return max($retryAfter ?? 0, $exponential) + random_int(0, 3);
    }
}
