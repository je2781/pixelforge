<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\GenerationSync;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request, GenerationSync $sync): JsonResponse
    {
        $payload = $request->getContent();

        if (! $this->hasValidSignature($payload, (string) $request->header('Pixelforge-Signature'))) {
            return response()->json(['error' => 'Invalid signature.'], 400);
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || ! isset($event['id'], $event['type'])) {
            return response()->json(['error' => 'Malformed event.'], 400);
        }

        if (! str_starts_with($event['type'], 'generation.')) {
            return response()->json(['received' => true]);
        }

        $remote = $event['data']['object'];

        try {
            // Recording the event and applying it commit together: if applying fails we answer 500,
            // nothing is recorded, and Pixelforge's retry gets a clean second chance.
            DB::transaction(function () use ($event, $remote, $request, $sync) {
                WebhookEvent::create([
                    'event_id' => $event['id'],
                    'type' => $event['type'],
                    'pixelforge_generation_id' => $remote['id'] ?? null,
                    'delivery_attempt' => $request->header('Pixelforge-Delivery-Attempt'),
                    'payload' => $event,
                ]);

                $generation = $this->findGeneration($remote);

                if ($generation === null) {
                    Log::warning('Pixelforge webhook for an unknown generation', ['event' => $event['id'], 'generation' => $remote['id'] ?? null]);

                    return;
                }

                $sync->apply($generation, $remote);
            });
        } catch (UniqueConstraintViolationException $e) {
            if (WebhookEvent::where('event_id', $event['id'])->exists()) {
                return response()->json(['received' => true, 'duplicate' => true]);
            }

            throw $e;
        }

        return response()->json(['received' => true]);
    }

    /** The signature is HMAC-SHA256 of "<timestamp>.<raw body>", sent as "t=<timestamp>,v1=<hex>". */
    private function hasValidSignature(string $payload, string $header): bool
    {
        $secret = config('pixelforge.webhook_secret');

        $parts = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key] = $value;
        }

        $timestamp = (int) ($parts['t'] ?? 0);
        $signature = $parts['v1'] ?? '';

        if (empty($secret) || $signature === '' || abs(time() - $timestamp) > config('pixelforge.webhook_tolerance')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', "{$timestamp}.{$payload}", $secret), $signature);
    }

    /** @param  array<string, mixed>  $remote */
    private function findGeneration(array $remote): ?Generation
    {
        $generation = Generation::where('pixelforge_id', $remote['id'])->first();

        // The webhook can beat our POST response, before we know Pixelforge's id. We sent our own id as metadata.
        $localId = $remote['metadata']['generation_id'] ?? null;

        return $generation ?? ($localId ? Generation::whereNull('pixelforge_id')->find($localId) : null);
    }
}
