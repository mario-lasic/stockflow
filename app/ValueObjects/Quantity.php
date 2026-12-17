<?php

namespace App\ValueObjects;

use App\Enums\UnitOfMeasurement;
use InvalidArgumentException;
use OverflowException;
use UnderflowException;

final readonly class Quantity
{
    private const int MAX_THOUSANDTHS = 999_999_999_999_999;

    private const int SCALE = 1000;

    private const int MAX_INTEGER_DIGITS = 12;

    private function __construct(
        private int $thousandths,
        private UnitOfMeasurement $unit,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public static function fromString(
        string $value,
        UnitOfMeasurement $unit,
    ): self {
        if (preg_match('/^(\d+)(?:\.(\d{1,3}))?$/D', $value, $matches) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Invalid quantity "%s". Expected a non-negative decimal with up to 3 decimals.', $value),
            );
        }

        $integerPart = ltrim($matches[1], '0');
        $integerPart = $integerPart === '' ? '0' : $integerPart;

        if (strlen($integerPart) > self::MAX_INTEGER_DIGITS) {
            throw new InvalidArgumentException('Quantity exceeds the maximum allowed value.');
        }

        $fractionPart = str_pad($matches[2] ?? '', 3, '0', STR_PAD_RIGHT);

        if ($unit === UnitOfMeasurement::Piece && $fractionPart !== '000') {
            throw new InvalidArgumentException('Pieces must be a whole number.');
        }

        $thousandths = ((int) $integerPart * self::SCALE) + (int) $fractionPart;

        if ($thousandths > self::MAX_THOUSANDTHS) {
            throw new InvalidArgumentException('Quantity exceeds the maximum allowed value.');
        }

        return new self($thousandths, $unit);
    }

    public function toDecimal(): string
    {
        return sprintf(
            '%d.%03d',
            intdiv($this->thousandths, self::SCALE),
            $this->thousandths % self::SCALE,
        );
    }

    /**
     * @throws InvalidArgumentException
     * @throws OverflowException
     */
    public function add(self $other): self
    {
        $this->assertSameUnit($other);

        if ($other->thousandths > self::MAX_THOUSANDTHS - $this->thousandths) {
            throw new OverflowException('Quantity addition exceeds the maximum allowed value.');
        }

        return new self($this->thousandths + $other->thousandths, $this->unit);
    }

    /**
     * @throws InvalidArgumentException
     * @throws UnderflowException
     */
    public function subtract(self $other): self
    {
        $this->assertSameUnit($other);

        if ($other->thousandths > $this->thousandths) {
            throw new UnderflowException('Quantity subtraction would result in a negative value.');
        }

        return new self($this->thousandths - $other->thousandths, $this->unit);
    }

    private function assertSameUnit(self $other): void
    {
        if ($this->unit !== $other->unit) {
            throw new InvalidArgumentException(
                sprintf(
                    'Cannot combine quantities with different units ("%s" and "%s").',
                    $this->unit->value,
                    $other->unit->value,
                ),
            );
        }
    }
}
