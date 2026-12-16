<?php

namespace Tests\Unit;

use App\Support\PosCheckoutCalculator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PosCheckoutCalculatorTest extends TestCase
{
    private function settings(array $overrides = []): array
    {
        return array_replace([
            'tax_enabled' => true, 'tax_type' => 'ppn', 'tax_rate_bps' => 1100,
            'rounding_enabled' => false, 'rounding_unit' => 100, 'rounding_mode' => 'down',
        ], $overrides);
    }

    public function test_manual_discount_then_voucher_then_tax_and_rounding_are_calculated(): void
    {
        $result = app(PosCheckoutCalculator::class)->calculate(10000, 'percentage', 10, $this->settings([
            'rounding_enabled' => true, 'rounding_mode' => 'up',
        ]), [
            'code' => 'SAVE5', 'min_subtotal' => 0, 'discount_type' => 'percentage',
            'discount_value' => 5, 'max_discount' => null,
        ]);

        $this->assertSame(1450, $result['discount']);
        $this->assertSame(450, $result['voucher_discount']);
        $this->assertSame(941, $result['tax']);
        $this->assertSame(9, $result['rounding_amount']);
        $this->assertSame(9500, $result['total']);
    }

    public function test_down_rounding_and_tax_disabled(): void
    {
        $result = app(PosCheckoutCalculator::class)->calculate(1019, 'amount', 0, $this->settings([
            'tax_enabled' => false, 'rounding_enabled' => true, 'rounding_unit' => 10, 'rounding_mode' => 'down',
        ]), null);

        $this->assertSame(0, $result['tax']);
        $this->assertSame(-9, $result['rounding_amount']);
        $this->assertSame(1010, $result['total']);
    }

    public function test_discount_percentage_over_one_hundred_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        app(PosCheckoutCalculator::class)->calculate(1000, 'percentage', 101, $this->settings(), null);
    }
}
