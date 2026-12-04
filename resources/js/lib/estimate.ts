import { decimalToNanos, withMarkup } from '@/lib/money';
import type { Pricing, TokenType } from '@/types';

export interface TokenRange {
    low: number;
    expected: number;
    high: number;
}

export interface Estimate {
    tokens: Record<TokenType, TokenRange>;
    /** What the user pays, markup included, in nanodollars. */
    cost: TokenRange;
}

/**
 * Mirrors App\Services\Pixelforge\CostCalculator::estimate(). The server
 * recomputes this on submit, so this copy only drives the live preview.
 */
export function estimateCost(
    pricing: Pricing,
    markupPercent: number,
    prompt: string,
    size: string,
    quality: string,
    referenceImages: number,
): Estimate {
    const t = pricing.tokens;
    const characters = [...prompt].length;
    const text = Math.ceil(characters / t.characters_per_text_token);
    const reasoning = t.reasoning[quality];
    const fixed = (count: number): TokenRange => ({ low: count, expected: count, high: count });

    const tokens: Record<TokenType, TokenRange> = {
        input_text_tokens: {
            low: Math.floor(round6(text * (1 - t.text_token_variance))),
            expected: text,
            high: Math.ceil(round6(text * (1 + t.text_token_variance))),
        },
        input_image_tokens: fixed(referenceImages * t.per_reference_image),
        output_tokens: fixed(t.output[quality][size]),
        reasoning_tokens: { low: reasoning.min, expected: Math.floor((reasoning.min + reasoning.max) / 2), high: reasoning.max },
    };

    const providerCost = (pick: keyof TokenRange) => {
        let scaled = 0;
        for (const type of Object.keys(tokens) as TokenType[]) {
            scaled += tokens[type][pick] * decimalToNanos(pricing.rates[type]);
        }

        return Math.floor((scaled + 500_000) / 1_000_000);
    };

    return {
        tokens,
        cost: {
            low: withMarkup(providerCost('low'), markupPercent),
            expected: withMarkup(providerCost('expected'), markupPercent),
            high: withMarkup(providerCost('high'), markupPercent),
        },
    };
}

function round6(value: number): number {
    return Math.round(value * 1e6) / 1e6;
}
