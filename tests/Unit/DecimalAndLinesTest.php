<?php

namespace Tests\Unit;

use App\Domain\Decimal;
use App\Domain\LineCalculator;
use App\Domain\PhoneNormalizer;
use App\Domain\RecapReconciler;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DecimalAndLinesTest extends TestCase
{
    public function test_rounding_is_half_up(): void
    {
        $this->assertSame('1.01', Decimal::round('1.005', 2));
        $this->assertSame('2', Decimal::round('1.5', 0));
        $this->assertSame('-2', Decimal::round('-1.5', 0));
    }

    public function test_quantity_from_amount_example_of_vision_board(): void
    {
        // 2 000 FCFA encaissés, prix 500 => 4 unités
        $r = LineCalculator::resolve(null, '500', '2000');
        $this->assertSame('4.000', $r['quantity']);
        $this->assertSame('2000.00', $r['total']);
    }

    public function test_decimal_quantity_total(): void
    {
        $r = LineCalculator::resolve('1.25', '800', null);
        $this->assertSame('1000.00', $r['total']);
    }

    public function test_amount_not_multiple_of_price_gives_decimal_quantity(): void
    {
        $r = LineCalculator::resolve(null, '500', '700');
        $this->assertSame('1.400', $r['quantity']);
    }

    public function test_negative_values_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LineCalculator::resolve('-1', '500', null);
    }

    public function test_zero_price_cannot_derive_quantity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LineCalculator::resolve(null, '0', '100');
    }

    public function test_recap_no_double_counting(): void
    {
        // Exemple du cahier des charges : 3 500 déjà saisis, récapitulatif 6 000 => 2 500 non détaillés.
        $r = RecapReconciler::reconcile('6000', '3500');
        $this->assertSame('2500.00', $r['undetailed']);
        $this->assertSame('6000.00', $r['final_total']);
        $this->assertFalse($r['discrepancy']);
    }

    public function test_recap_lower_than_detailed_is_a_discrepancy_never_negative(): void
    {
        $r = RecapReconciler::reconcile('3000', '3500');
        $this->assertSame('0.00', $r['undetailed']);
        $this->assertTrue($r['discrepancy']);
        $this->assertSame('500.00', $r['shortfall']);
        $this->assertSame('3500.00', $r['final_total']);
    }

    public function test_phone_normalization(): void
    {
        $this->assertSame('+22890123456', PhoneNormalizer::normalize('+228 90 12 34 56'));
        $this->assertSame('+22890123456', PhoneNormalizer::normalize('90 12 34 56'));
        $this->assertSame('+22890123456', PhoneNormalizer::normalize('0022890123456'));
        $this->assertNull(PhoneNormalizer::normalize('abc'));
        $this->assertNull(PhoneNormalizer::normalize('+12'));
    }
}
