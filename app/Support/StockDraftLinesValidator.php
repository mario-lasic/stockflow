<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\ValueObjects\Quantity;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class StockDraftLinesValidator
{
    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'lines' => [
                'present',
                'array',
                'list',
            ],
            'lines.*' => [
                'required',
                'array:product_id,quantity',
            ],
            'lines.*.product_id' => [
                'required',
                'integer',
                'min:1',
                'distinct',
            ],
            'lines.*.quantity' => [
                'required',
                'string',
            ],
        ];
    }

    /**
     * @param  list<array{product_id: int|string, quantity: string}>  $validatedLines
     * @return list<array{product_id: int, unit: UnitOfMeasurement, quantity: string}>
     *
     * @throws ValidationException
     */
    public static function normalize(array $validatedLines): array
    {
        $products = Product::query()
            ->whereIn('id', array_column($validatedLines, 'product_id'))
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $normalizedLines = [];
        $errors = [];

        foreach ($validatedLines as $index => $line) {
            $product = $products->get((int) $line['product_id']);

            if ($product === null) {
                $errors["lines.$index.product_id"] =
                    'The selected product does not exist or is inactive.';

                continue;
            }

            try {
                $quantity = Quantity::fromString(
                    $line['quantity'],
                    $product->unit,
                );
            } catch (InvalidArgumentException $exception) {
                $errors["lines.$index.quantity"] =
                    $exception->getMessage();

                continue;
            }

            if ($quantity->toDecimal() === '0.000') {
                $errors["lines.$index.quantity"] =
                    'Quantity must be greater than zero.';

                continue;
            }

            $normalizedLines[] = [
                'product_id' => $product->id,
                'unit' => $product->unit,
                'quantity' => $quantity->toDecimal(),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $normalizedLines;
    }
}
