<?php

namespace App\Services\Pixelforge;

use App\Support\Money;

/**
 * Works out Pixelforge's cost from token counts and per-1M-token rates.
 * Pixelforge never tells us a price, so this is the only source of costs.
 */
class CostCalculator
{
    public const TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    /**
     * @param  array<string, int>  $tokens  Token counts keyed by token type.
     * @param  array<string, string>  $rates  Decimal dollars per 1M tokens keyed by token type.
     * @return int Cost in nanodollars.
     */
    public function cost(array $tokens, array $rates): int
    {
        // Sum tokens × (nanodollars per 1M tokens), then divide once, so nothing is rounded per line.
        $scaled = 0;

        foreach (self::TOKEN_TYPES as $type) {
            $scaled += (int) ($tokens[$type] ?? 0) * Money::fromDecimal((string) ($rates[$type] ?? '0'));
        }

        // Exact for any rate with up to three decimals; otherwise round half up.
        return intdiv($scaled + 500_000, 1_000_000);
    }

    /**
     * Estimate a generation before submitting it. Output and image tokens are
     * exact; text tokens and reasoning tokens are only known afterwards.
     *
     * @param  array<string, mixed>  $pricing  The GET /v1/pricing response.
     * @return array{low: int, expected: int, high: int} Provider cost in nanodollars.
     */
    public function estimate(array $pricing, string $prompt, string $size, string $quality, int $referenceImages): array
    {
        $t = $pricing['tokens'];

        $text = (int) ceil(mb_strlen($prompt) / $t['characters_per_text_token']);
        $variance = (float) $t['text_token_variance'];
        $fixed = [
            'input_image_tokens' => $referenceImages * $t['per_reference_image'],
            'output_tokens' => $t['output'][$quality][$size],
        ];
        $reasoning = $t['reasoning'][$quality];

        $costFor = fn (int $textTokens, int $reasoningTokens) => $this->cost([
            ...$fixed,
            'input_text_tokens' => $textTokens,
            'reasoning_tokens' => $reasoningTokens,
        ], $pricing['rates']);

        return [
            'low' => $costFor((int) floor(round($text * (1 - $variance), 6)), $reasoning['min']),
            'expected' => $costFor($text, intdiv($reasoning['min'] + $reasoning['max'], 2)),
            'high' => $costFor((int) ceil(round($text * (1 + $variance), 6)), $reasoning['max']),
        ];
    }
}
