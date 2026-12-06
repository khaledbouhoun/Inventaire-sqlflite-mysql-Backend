<?php

namespace App\Services;

/**
 * Safe evaluator for inventory quantity expressions such as "12", "3*4+2",
 * "2,5*(4-1)". Supports numbers (decimal point or comma), + - * / ^,
 * parentheses and unary minus. No eval(), no functions, no variables.
 *
 * Returns null for anything it cannot evaluate to a finite number, so an
 * invalid expression can never turn into a misleading quantity such as 0.
 */
class QuantityExpression
{
    private string $s;
    private int $i;

    public static function evaluate(?string $expression): ?float
    {
        if ($expression === null) {
            return null;
        }
        $expr = trim($expression);
        if ($expr === '' || strlen($expr) > 255) {
            return null;
        }
        $parser = new self();
        $parser->s = str_replace(' ', '', $expr);
        $parser->i = 0;
        try {
            $value = $parser->parseSum();
            if ($parser->i !== strlen($parser->s)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        return is_finite($value) ? $value : null;
    }

    /** True when $qte is the value of $exp (within rounding). */
    public static function matches(string $exp, float $qte): ?bool
    {
        $v = self::evaluate($exp);
        return $v === null ? null : abs($v - $qte) <= 1e-6 * max(1.0, abs($v));
    }

    private function peek(): string
    {
        return $this->s[$this->i] ?? '';
    }

    private function parseSum(): float
    {
        $v = $this->parseProduct();
        while (in_array($this->peek(), ['+', '-'], true)) {
            $op = $this->s[$this->i++];
            $r = $this->parseProduct();
            $v = $op === '+' ? $v + $r : $v - $r;
        }
        return $v;
    }

    private function parseProduct(): float
    {
        $v = $this->parsePower();
        while (in_array($this->peek(), ['*', '/'], true)) {
            $op = $this->s[$this->i++];
            $r = $this->parsePower();
            if ($op === '/') {
                if ($r == 0.0) {
                    throw new \DivisionByZeroError();
                }
                $v /= $r;
            } else {
                $v *= $r;
            }
        }
        return $v;
    }

    private function parsePower(): float
    {
        $base = $this->parseUnary();
        if ($this->peek() === '^') {
            $this->i++;
            return $base ** $this->parsePower(); // right-associative
        }
        return $base;
    }

    private function parseUnary(): float
    {
        if ($this->peek() === '-') {
            $this->i++;
            return -$this->parseUnary();
        }
        if ($this->peek() === '+') {
            $this->i++;
            return $this->parseUnary();
        }
        return $this->parseAtom();
    }

    private function parseAtom(): float
    {
        if ($this->peek() === '(') {
            $this->i++;
            $v = $this->parseSum();
            if ($this->peek() !== ')') {
                throw new \UnexpectedValueException('missing )');
            }
            $this->i++;
            return $v;
        }
        if (!preg_match('/\G(\d+(?:[.,]\d+)?|[.,]\d+)/', $this->s, $m, 0, $this->i)) {
            throw new \UnexpectedValueException('number expected');
        }
        $this->i += strlen($m[1]);
        return (float) str_replace(',', '.', $m[1]);
    }
}
