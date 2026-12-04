<?php

namespace Tests\Unit;

use App\Services\Pixelforge\CostCalculator;
use App\Support\Money;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\PixelforgeFixtures;

class MoneyTest extends TestCase
{
    use PixelforgeFixtures;

    public function test_it_parses_and_formats_exact_decimals(): void
    {
        $this->assertSame(46_125_000, Money::fromDecimal('0.046125000'));
        $this->assertSame(5_000_000_000, Money::fromDecimal('5.00'));
        $this->assertSame(12_500_000_000, Money::fromDecimal('12.5'));
        $this->assertSame('0.373875000', Money::toDecimal(373_875_000));
        $this->assertSame('-1.000000001', Money::toDecimal(-1_000_000_001));
    }

    public function test_markup_rounds_fractions_of_a_nanodollar_up(): void
    {
        $this->assertSame(125, Money::withMarkup(100, 25));
        $this->assertSame(2, Money::withMarkup(1, 25)); // 1.25 → 2
        $this->assertSame(0, Money::withMarkup(0, 25));
    }

    public function test_cost_matches_the_docs_succeeded_example(): void
    {
        $cost = (new CostCalculator)->cost([
            'input_text_tokens' => 12,
            'input_image_tokens' => 765,
            'output_tokens' => 6450,
            'reasoning_tokens' => 3184,
        ], self::RATES);

        // 0.00006 + 0.00765 + 0.258 + 0.0398
        $this->assertSame('0.305510000', Money::toDecimal($cost));
    }

    public function test_cost_matches_the_docs_usage_example(): void
    {
        $cost = (new CostCalculator)->cost([
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
        ], self::RATES);

        $this->assertSame('0.169080000', Money::toDecimal($cost));
    }

    public function test_estimate_high_matches_the_docs_worked_maximum(): void
    {
        $estimate = (new CostCalculator)->estimate($this->pricing(), str_repeat('a', 400), '1536x1024', 'high', 2);

        $this->assertSame('0.373875000', Money::toDecimal($estimate['high']));
        $this->assertLessThan($estimate['high'], $estimate['expected']);
        $this->assertLessThan($estimate['expected'], $estimate['low']);
    }

    public function test_estimate_counts_unicode_characters_not_bytes(): void
    {
        $calculator = new CostCalculator;

        $this->assertSame(
            $calculator->estimate($this->pricing(), 'abcd', '1024x1024', 'low', 0),
            $calculator->estimate($this->pricing(), 'éèêë', '1024x1024', 'low', 0),
        );
    }
}
