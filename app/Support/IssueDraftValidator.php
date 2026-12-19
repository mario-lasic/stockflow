<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\UnitOfMeasurement;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class IssueDraftValidator
{
    /**
     * @param  array<mixed>  $lines
     * @return array{
     *     warehouse_id: int,
     *     reason: string,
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
        ?string $reason,
        ?string $externalReference,
        array $lines,
    ): array {
        $reason = trim($reason ?? '', " \t\n\r\x0B\x0C");

        $validated = Validator::make([
            'warehouse_id' => $warehouseId,
            'reason' => $reason,
            'external_reference' => $externalReference,
            'lines' => $lines,
        ], [
            'warehouse_id' => [
                'required',
                'integer',
                Rule::exists('warehouses', 'id')
                    ->where('is_active', true),
            ],
            'reason' => [
                'required',
                'string',
                'max:1000',
                'not_regex:/\x00/',
            ],
            'external_reference' => [
                'nullable',
                'string',
                'max:255',
                'not_regex:/\x00/',
            ],
            ...StockDraftLinesValidator::rules(),
        ])->validate();

        /** @var list<array{product_id: int|string, quantity: string}> $validatedLines */
        $validatedLines = $validated['lines'];

        return [
            'warehouse_id' => $warehouseId,
            'reason' => $reason,
            'external_reference' => $externalReference,
            'lines' => StockDraftLinesValidator::normalize($validatedLines),
        ];
    }
}
