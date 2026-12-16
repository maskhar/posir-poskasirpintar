<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/** Shared server calculation for manual discount, voucher, tax, and tender rounding. */
class PosCheckoutCalculator
{
    /** @param array<string,mixed> $settings @param array<string,mixed>|null $voucher @return array<string,int|string|null> */
    public function calculate(int $subtotal, string $discountMode, int $discountValue, array $settings, ?array $voucher): array
    {
        if ($subtotal < 0 || $discountValue < 0 || ! in_array($discountMode, ['amount', 'percentage'], true)) {
            throw ValidationException::withMessages(['discount_value' => 'Diskon transaksi tidak valid.']);
        }
        if ($discountMode === 'percentage' && $discountValue > 100) {
            throw ValidationException::withMessages(['discount_value' => 'Persentase diskon maksimal 100%.']);
        }

        $manualDiscount = $discountMode === 'percentage'
            ? $this->percentage($subtotal, $discountValue)
            : min($subtotal, $discountValue);
        $voucherDiscount = 0;
        $voucherCode = null;

        if ($voucher !== null) {
            if ($subtotal < (int) ($voucher['min_subtotal'] ?? 0)) {
                throw ValidationException::withMessages(['voucher_code' => 'Subtotal belum memenuhi minimum voucher.']);
            }
            $eligibleSubtotal = $subtotal - $manualDiscount;
            $voucherDiscount = ($voucher['discount_type'] ?? null) === 'percentage'
                ? $this->percentage($eligibleSubtotal, (int) $voucher['discount_value'])
                : min($eligibleSubtotal, (int) $voucher['discount_value']);
            if ($voucher['max_discount'] ?? null) {
                $voucherDiscount = min($voucherDiscount, (int) $voucher['max_discount']);
            }
            $voucherCode = (string) $voucher['code'];
        }

        $discount = min($subtotal, $manualDiscount + $voucherDiscount);
        $taxableSubtotal = $subtotal - $discount;
        $taxEnabled = (bool) ($settings['tax_enabled'] ?? false);
        $taxRateBps = $taxEnabled ? max(0, (int) ($settings['tax_rate_bps'] ?? 0)) : 0;
        if ($taxEnabled && ! in_array($settings['tax_type'] ?? null, ['ppn', 'pb1'], true)) {
            throw ValidationException::withMessages(['checkout_settings' => 'Jenis pajak tidak valid.']);
        }
        if ($taxRateBps > 10000) {
            throw ValidationException::withMessages(['checkout_settings' => 'Tarif pajak maksimal 100%.']);
        }
        $tax = $taxEnabled ? $this->percentage($taxableSubtotal, $taxRateBps, 10000, true) : 0;
        if ($taxableSubtotal > PHP_INT_MAX - $tax) {
            throw ValidationException::withMessages(['items' => 'Total transaksi melebihi batas nominal.']);
        }
        $preRoundingTotal = $taxableSubtotal + $tax;
        $unit = (int) ($settings['rounding_unit'] ?? 100);
        $roundingAmount = 0;
        if (($settings['rounding_enabled'] ?? false) && in_array($unit, [10, 100], true)) {
            $remainder = $preRoundingTotal % $unit;
            if ($remainder !== 0) {
                if (($settings['rounding_mode'] ?? 'down') === 'up') {
                    $roundingAmount = $unit - $remainder;
                } else {
                    $roundingAmount = -$remainder;
                }
            }
        }
        if ($roundingAmount > 0 && $preRoundingTotal > PHP_INT_MAX - $roundingAmount) {
            throw ValidationException::withMessages(['items' => 'Total transaksi melebihi batas nominal.']);
        }

        return [
            'discount_mode' => $discountMode,
            'discount_value' => $discountValue,
            'discount' => $discount,
            'voucher_code' => $voucherCode,
            'voucher_discount' => $voucherDiscount,
            'tax_type' => $taxEnabled ? (string) ($settings['tax_type'] ?? 'ppn') : null,
            'tax_rate_bps' => $taxRateBps,
            'tax' => $tax,
            'rounding_amount' => $roundingAmount,
            'total' => $preRoundingTotal + $roundingAmount,
        ];
    }

    private function percentage(int $amount, int $value, int $denominator = 100, bool $halfUp = false): int
    {
        if ($value < 0 || $value > $denominator) {
            throw ValidationException::withMessages(['discount_value' => 'Persentase berada di luar rentang yang diizinkan.']);
        }
        // Split before multiplication to avoid overflowing large integer totals.
        $whole = intdiv($amount, $denominator) * $value;
        $fractionNumerator = ($amount % $denominator) * $value;
        return $whole + intdiv($fractionNumerator + ($halfUp ? intdiv($denominator, 2) : 0), $denominator);
    }
}
