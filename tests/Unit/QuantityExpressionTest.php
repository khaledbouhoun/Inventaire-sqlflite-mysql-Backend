<?php

namespace Tests\Unit;

use App\Services\QuantityExpression;
use PHPUnit\Framework\TestCase;

/**
 * Same cases as the mobile app's test/auth_and_quantity_test.dart: the phone
 * and the server must agree on every expression.
 */
class QuantityExpressionTest extends TestCase
{
    public function test_valid_expressions(): void
    {
        $cases = ['12' => 12, '3*4+2' => 14, '2,5*(4-1)' => 7.5, ' 10 / 4 ' => 2.5, '-3+5' => 2, '2^3^2' => 512, '5.' => 5, '.5' => 0.5];
        foreach ($cases as $exp => $value) {
            $this->assertEqualsWithDelta($value, QuantityExpression::evaluate((string) $exp), 1e-9, (string) $exp);
        }
    }

    public function test_invalid_expressions_give_null_never_zero(): void
    {
        foreach ([null, '', '   ', '2*(', '1/0', 'abc', '3+', '2**3', '()', '1e5', '1..2', '0^-1', str_repeat('9', 300)] as $bad) {
            $this->assertNull(QuantityExpression::evaluate($bad), var_export($bad, true));
        }
    }

    public function test_matches_with_rounding_tolerance(): void
    {
        $this->assertTrue(QuantityExpression::matches('1/3', 0.3333333333));
        $this->assertFalse(QuantityExpression::matches('2*3', 7));
        $this->assertNull(QuantityExpression::matches('2*(', 0));
    }
}
