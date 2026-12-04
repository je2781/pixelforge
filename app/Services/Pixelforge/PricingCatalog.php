<?php

namespace App\Services\Pixelforge;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Current Pixelforge rates and token rules, read from GET /v1/pricing rather
 * than hardcoded. Used for estimates only: actual costs use the rates each
 * generation was created with.
 */
class PricingCatalog
{
    private const FRESH_KEY = 'pixelforge.pricing';

    private const LAST_KNOWN_KEY = 'pixelforge.pricing.last_known';

    public function __construct(private readonly PixelforgeClient $client) {}

    /** @return array<string, mixed> */
    public function current(): array
    {
        return Cache::remember(self::FRESH_KEY, now()->addMinutes(10), function () {
            try {
                $pricing = $this->client->pricing();
                Cache::forever(self::LAST_KNOWN_KEY, $pricing);

                return $pricing;
            } catch (Throwable $e) {
                // An estimate from slightly stale rates beats no estimate at all.
                Log::warning('Could not fetch Pixelforge pricing', ['error' => $e->getMessage()]);

                return Cache::get(self::LAST_KNOWN_KEY) ?? throw $e;
            }
        });
    }
}
