<?php

namespace Tests\Unit\ValueObjects;

use App\Enums\UnitOfMeasurement;
use App\ValueObjects\Quantity;
use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnderflowException;

class QuantityTest extends TestCase
{
    public static function validQuantities(): array
    {
        return [
            'zero' => ['0', UnitOfMeasurement::Kilogram, '0.000'],
            'zero pieces' => ['0', UnitOfMeasurement::Piece, '0.000'],
            'one decimal' => ['0.1', UnitOfMeasurement::Kilogram, '0.100'],
            'two decimals' => ['12.34', UnitOfMeasurement::Meter, '12.340'],
            'three decimals' => ['1.125', UnitOfMeasurement::Kilogram, '1.125'],
            'minimum positive' => ['0.001', UnitOfMeasurement::Liter, '0.001'],
            'whole pieces' => ['12', UnitOfMeasurement::Piece, '12.000'],
            'zero fractional pieces' => ['1.000', UnitOfMeasurement::Piece, '1.000'],
            'leading zeroes' => ['00012.030', UnitOfMeasurement::Liter, '12.030'],
            'maximum quantity' => ['999999999999.999', UnitOfMeasurement::Kilogram, '999999999999.999'],
            'maximum whole pieces' => ['999999999999', UnitOfMeasurement::Piece, '999999999999.000'],
        ];
    }

    #[DataProvider('validQuantities')]
    public function test_quantity_is_represented_as_an_exact_fixed_scale_decimal(string $value, UnitOfMeasurement $unit, string $expected): void
    {
        $quantity = Quantity::fromString($value, $unit);

        $this->assertSame($expected, $quantity->toDecimal());
    }

    public static function invalidQuantities(): array
    {
        return [
            'empty value' => ['', UnitOfMeasurement::Kilogram],
            'whitespace' => [' 1.25 ', UnitOfMeasurement::Kilogram],
            'negative' => ['-0.1', UnitOfMeasurement::Kilogram],
            'explicit plus sign' => ['+1.25', UnitOfMeasurement::Kilogram],
            'scientific notation' => ['1e3', UnitOfMeasurement::Liter],
            'decimal comma' => ['1,25', UnitOfMeasurement::Meter],
            'missing integer part' => ['.5', UnitOfMeasurement::Kilogram],
            'missing fractional part' => ['1.', UnitOfMeasurement::Liter],
            'non-numeric' => ['NaN', UnitOfMeasurement::Kilogram],
            'infinity' => ['Infinity', UnitOfMeasurement::Kilogram],
            'too many decimal digits' => ['1.0001', UnitOfMeasurement::Kilogram],
            'excess precision even when trailing zero' => ['1.2500', UnitOfMeasurement::Meter],
            'fractional pieces' => ['1.001', UnitOfMeasurement::Piece],
            'fractional pieces below one' => ['0.5', UnitOfMeasurement::Piece],
            'above storage range' => ['1000000000000.000', UnitOfMeasurement::Kilogram],
            'beyond PHP integer range' => ['999999999999999999999999999999999', UnitOfMeasurement::Kilogram],
        ];
    }

    #[DataProvider('invalidQuantities')]
    public function test_invalid_quantity_is_rejected_before_conversion_or_rounding(string $value, UnitOfMeasurement $unit): void
    {
        $this->expectException(InvalidArgumentException::class);

        Quantity::fromString($value, $unit);
    }

    public function test_addition_uses_exact_arithmetic_without_mutating_operands(): void
    {
        $first = Quantity::fromString('0.1', UnitOfMeasurement::Kilogram);
        $second = Quantity::fromString('0.2', UnitOfMeasurement::Kilogram);

        $result = $first->add($second);

        $this->assertSame('0.300', $result->toDecimal());
        $this->assertSame('0.100', $first->toDecimal());
        $this->assertSame('0.200', $second->toDecimal());
    }

    public function test_addition_can_reach_the_exact_storage_limit(): void
    {
        $first = Quantity::fromString('999999999999.998', UnitOfMeasurement::Meter);
        $second = Quantity::fromString('0.001', UnitOfMeasurement::Meter);

        $this->assertSame('999999999999.999', $first->add($second)->toDecimal());
    }

    public function test_addition_rejects_storage_overflow(): void
    {
        $first = Quantity::fromString('999999999999.999', UnitOfMeasurement::Liter);
        $second = Quantity::fromString('0.001', UnitOfMeasurement::Liter);

        $this->expectException(OverflowException::class);

        $first->add($second);
    }

    public function test_subtraction_is_exact_and_can_reach_zero(): void
    {
        $first = Quantity::fromString('0.3', UnitOfMeasurement::Kilogram);
        $second = Quantity::fromString('0.2', UnitOfMeasurement::Kilogram);

        $this->assertSame('0.100', $first->subtract($second)->toDecimal());
        $this->assertSame('0.000', $first->subtract($first)->toDecimal());
        $this->assertSame('0.300', $first->toDecimal());
        $this->assertSame('0.200', $second->toDecimal());
    }

    public function test_subtraction_cannot_create_negative_quantity(): void
    {
        $first = Quantity::fromString('0.100', UnitOfMeasurement::Kilogram);
        $second = Quantity::fromString('0.101', UnitOfMeasurement::Kilogram);

        $this->expectException(UnderflowException::class);

        $first->subtract($second);
    }

    public function test_quantities_with_different_units_cannot_be_added(): void
    {
        $first = Quantity::fromString('1', UnitOfMeasurement::Piece);
        $second = Quantity::fromString('1', UnitOfMeasurement::Kilogram);

        $this->expectException(InvalidArgumentException::class);

        $first->add($second);
    }

    public function test_quantities_with_different_units_cannot_be_subtracted(): void
    {
        $first = Quantity::fromString('1', UnitOfMeasurement::Meter);
        $second = Quantity::fromString('1', UnitOfMeasurement::Liter);

        $this->expectException(InvalidArgumentException::class);

        $first->subtract($second);
    }
}
