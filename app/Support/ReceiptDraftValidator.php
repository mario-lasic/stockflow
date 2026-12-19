<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\UnitOfMeasurement;
use App\Models\Product;
use App\ValueObjects\Quantity;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ReceiptDraftValidator
{
    /**
     * @param  array<mixed>  $lines
     * @return array{
     *     warehouse_id: int,
     *     supplier_id: int,
     *     external_reference: string|null,
     *     lines: list<array{
     *         product_id: int,
     *         unit: UnitOfMeasurement,
     *         quantity: string
     *     }>
     * }
     *
     * @throws ValidationException
     */
    public function validate(
        int $warehouseId,
        int $supplierId,
        ?string $externalReference,
        array $lines,
    ): array {
        $validated = Validator::make([
            'warehouse_id' => $warehouseId,
            'supplier_id' => $supplierId,
            'external_reference' => $externalReference,
            'lines' => $lines,
        ], [
            'warehouse_id' => [
                'required',
                'integer',
                Rule::exists('warehouses', 'id')
                    ->where('is_active', true),
            ],
            'supplier_id' => [
                'required',
                'integer',
                Rule::exists('suppliers', 'id')
                    ->where('is_active', true),
            ],
            'external_reference' => [
                'nullable',
                'string',
                'max:255',
            ],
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
        ])->validate();

        /** @var list<array{product_id: int|string, quantity: string}> $validatedLines */
        $validatedLines = $validated['lines'];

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

        return [
            'warehouse_id' => $warehouseId,
            'supplier_id' => $supplierId,
            'external_reference' => $externalReference,
            'lines' => $normalizedLines,
        ];
    }
}
