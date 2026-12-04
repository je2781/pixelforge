<?php

namespace Tests\Concerns;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use App\Support\Money;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait PixelforgeFixtures
{
    protected const SECRET = 'whsec_test';

    protected const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    protected function setUpPixelforge(): void
    {
        config([
            'pixelforge.webhook_secret' => self::SECRET,
            'pixelforge.base_url' => 'https://pixelforge.test/v1',
            'pixelforge.api_key' => 'pf_test',
        ]);
    }

    /** The GET /v1/pricing response from the docs. */
    protected function pricing(): array
    {
        return [
            'object' => 'pricing',
            'rates' => self::RATES,
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => 0.15,
                'per_reference_image' => 765,
                'output' => [
                    'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                    'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                    'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
                ],
                'reasoning' => [
                    'low' => ['min' => 0, 'max' => 500],
                    'medium' => ['min' => 200, 'max' => 2000],
                    'high' => ['min' => 1000, 'max' => 8000],
                ],
            ],
        ];
    }

    /** A generation that has been submitted and accepted, with its worst case held from a funded balance. */
    protected function acceptedGeneration(array $attributes = [], int $balanceDollars = 10): Generation
    {
        $user = User::factory()->create();
        app(CreditLedger::class)->purchase($user, Money::fromDollars($balanceDollars));

        $generation = $user->generations()->create([
            'status' => GenerationStatus::Queued,
            'pixelforge_id' => 'gen_'.Str::random(10),
            'idempotency_key' => (string) Str::uuid(),
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/style.png'],
            'estimated_cost_nano' => 300_000_000,
            'max_cost_nano' => 467_343_750,
            ...$attributes,
        ]);

        app(CreditLedger::class)->hold($generation);

        return $generation->fresh();
    }

    /** A Pixelforge generation object, as in the docs' succeeded example. */
    protected function remote(Generation $generation, string $status, array $overrides = []): array
    {
        $base = [
            'id' => $generation->pixelforge_id ?? 'gen_remote',
            'object' => 'generation',
            'status' => $status,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_images' => $generation->reference_images,
            'metadata' => ['generation_id' => (string) $generation->id],
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'rates' => self::RATES,
            'error' => null,
            'created_at' => '2026-11-04T14:03:11Z',
            'started_at' => $status === 'queued' ? null : '2026-11-04T14:03:13Z',
            'completed_at' => null,
        ];

        if ($status === 'succeeded') {
            $base = [...$base,
                'image_url' => 'https://pixelforge.promptedit.dev/images/x.png?signature=abc',
                'image_url_expires_at' => now()->addDay()->toIso8601ZuluString(),
                'usage' => [
                    'input_text_tokens' => 12,
                    'input_image_tokens' => 765,
                    'output_tokens' => 6450,
                    'reasoning_tokens' => 3184,
                    'total_tokens' => 10411,
                ],
                'completed_at' => '2026-11-04T14:03:29Z',
            ];
        }

        if ($status === 'failed') {
            $base = [...$base,
                'error' => ['code' => 'generation_failed', 'message' => 'The model could not produce an image for this prompt.'],
                'completed_at' => '2026-11-04T14:03:29Z',
            ];
        }

        return array_replace($base, $overrides);
    }

    protected function sendWebhook(array $object, ?string $eventId = null, ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $event = [
            'id' => $eventId ?? 'evt_'.Str::random(12),
            'object' => 'event',
            'type' => 'generation.'.$object['status'],
            'created_at' => now()->toIso8601ZuluString(),
            'data' => ['object' => $object],
        ];

        $body = json_encode($event);
        $timestamp ??= time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", $secret ?? self::SECRET);

        return $this->call('POST', '/webhooks/pixelforge', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'HTTP_PIXELFORGE_EVENT_ID' => $event['id'],
            'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => '1',
        ], $body);
    }
}
