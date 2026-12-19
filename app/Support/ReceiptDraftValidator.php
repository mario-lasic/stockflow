<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\UnitOfMeasurement;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
            ...StockDraftLinesValidator::rules(),
        ])->validate();

        /** @var list<array{product_id: int|string, quantity: string}> $validatedLines */
        $validatedLines = $validated['lines'];

        return [
            'warehouse_id' => $warehouseId,
            'supplier_id' => $supplierId,
            'external_reference' => $externalReference,
            'lines' => StockDraftLinesValidator::normalize($validatedLines),
        ];
    }
}
