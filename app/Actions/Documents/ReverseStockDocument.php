<?php

declare(strict_types=1);

namespace App\Actions\Documents;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementType;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockDocumentReversal;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Locks\AdministratorContinuityLock;
use App\ValueObjects\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use OverflowException;
use UnderflowException;

final class ReverseStockDocument
{
    public function handle(
        User $actor,
        StockDocument $document,
        int $expectedVersion,
        ?string $reason,
    ): StockDocument {
        return DB::transaction(function () use ($actor, $document, $expectedVersion, $reason): StockDocument {
            AdministratorContinuityLock::acquire();

            $locked = StockDocument::query()
                ->visibleTo($actor)
                ->whereKey($document->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new AuthorizationException;
            }

            Gate::forUser($actor)->authorize('reverse', $locked);

            if ($locked->status === StockDocumentStatus::Reversed || $locked->reversal()->exists()) {
                throw ValidationException::withMessages([
                    'document' => 'This document has already been reversed.',
                ]);
            }

            if ($locked->status !== StockDocumentStatus::Posted) {
                throw ValidationException::withMessages([
                    'document' => 'Only posted documents can be reversed.',
                ]);
            }

            if ($locked->lock_version !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'lock_version' => 'The document was modified by someone else. Reload and try again.',
                ]);
            }

            $normalizedReason = $this->validateReason($reason);

            $warehouse = Warehouse::query()->whereKey($locked->warehouse_id)->first();

            if ($warehouse === null || ! $warehouse->is_active) {
                throw ValidationException::withMessages([
                    'warehouse_id' => 'The warehouse is inactive or missing. Reactivate it before reversing this document.',
                ]);
            }

            // The original supplier is a historical reference, not a new procurement.
            $lines = $locked->lines()->orderBy('product_id')->get()->values();
            $movements = StockMovement::query()
                ->where('stock_document_id', $locked->id)
                ->get();

            if ($lines->isEmpty()
                || $movements->count() !== $lines->count()
                || StockMovement::query()->whereIn('reverses_movement_id', $movements->pluck('id'))->exists()) {
                throw ValidationException::withMessages([
                    'document' => 'The original movement history is incomplete or inconsistent.',
                ]);
            }

            $originals = $movements->keyBy('stock_document_line_id');
            $products = Product::query()
                ->whereIn('id', $lines->pluck('product_id'))
                ->get()
                ->keyBy('id');

            $receipt = $locked->type === StockDocumentType::Receipt;
            $errors = [];
            $prepared = [];

            foreach ($lines as $index => $line) {
                $product = $products->get($line->product_id);
                $original = $originals->get($line->id);

                if ($product === null || ! $product->is_active) {
                    $errors["lines.$index.product_id"] = 'The product is archived or missing. Reactivate it before reversing this document.';

                    continue;
                }

                if ($product->unit !== $line->unit) {
                    $errors["lines.$index.unit"] = 'The product unit of measure does not match the original document.';

                    continue;
                }

                try {
                    $quantity = Quantity::fromString($line->quantity, $line->unit);
                } catch (InvalidArgumentException $exception) {
                    $errors["lines.$index.quantity"] = $exception->getMessage();

                    continue;
                }

                if ($quantity->toDecimal() === '0.000'
                    || $original === null
                    || ! $this->matchesOriginal($locked, $line, $original, $quantity)) {
                    $errors["lines.$index.quantity"] = 'The original movement history is incomplete or inconsistent.';

                    continue;
                }

                $balance = InventoryBalance::query()
                    ->where('product_id', $line->product_id)
                    ->where('warehouse_id', $locked->warehouse_id)
                    ->lockForUpdate()
                    ->first();

                // A successfully posted document has an existing balance, even at zero.
                if ($balance === null) {
                    $errors["lines.$index.quantity"] = 'The original inventory balance is missing.';

                    continue;
                }

                try {
                    $available = Quantity::fromString($balance->quantity, $line->unit);
                    $remaining = $receipt
                        ? $available->subtract($quantity)
                        : $available->add($quantity);
                } catch (UnderflowException) {
                    $errors["lines.$index.quantity"] = sprintf(
                        'Insufficient stock to reverse this receipt. Available: %s %s. Required: %s %s.',
                        $balance->quantity,
                        $line->unit->value,
                        $quantity->toDecimal(),
                        $line->unit->value,
                    );

                    continue;
                } catch (InvalidArgumentException|OverflowException $exception) {
                    $errors["lines.$index.quantity"] = $exception->getMessage();

                    continue;
                }

                $prepared[] = [$original, $balance, $remaining, $receipt ? '-'.$quantity->toDecimal() : $quantity->toDecimal()];
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $reversedAt = now()->toImmutable();
            $reversal = new StockDocumentReversal;
            $reversal->forceFill([
                'stock_document_id' => $locked->id,
                'actor_id' => $actor->id,
                'reason' => $normalizedReason,
                'occurred_at' => $reversedAt,
            ])->save();

            foreach ($prepared as [$original, $balance, $remaining, $delta]) {
                $balance->forceFill(['quantity' => $remaining->toDecimal()])->save();

                (new StockMovement)->forceFill([
                    'stock_document_id' => $original->stock_document_id,
                    'stock_document_line_id' => $original->stock_document_line_id,
                    'product_id' => $original->product_id,
                    'warehouse_id' => $original->warehouse_id,
                    'actor_id' => $actor->id,
                    'reversal_id' => $reversal->id,
                    'reverses_movement_id' => $original->id,
                    'type' => StockMovementType::Reversal,
                    'unit' => $original->unit,
                    'quantity_delta' => $delta,
                    'occurred_at' => $reversedAt,
                ])->save();
            }

            $locked->forceFill([
                'status' => StockDocumentStatus::Reversed,
                'lock_version' => $locked->lock_version + 1,
            ])->save();

            return $locked->load(['lines', 'reversal']);
        }, 3);
    }

    private function validateReason(?string $reason): string
    {
        if ($reason === null || str_contains($reason, "\0")) {
            throw ValidationException::withMessages([
                'reason' => 'A reversal requires a non-blank reason of at most 1000 characters.',
            ]);
        }

        $reason = trim($reason);

        if (preg_match('/[^\p{Z}\s]/u', $reason) !== 1 || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages([
                'reason' => 'A reversal requires a non-blank reason of at most 1000 characters.',
            ]);
        }

        return $reason;
    }

    private function matchesOriginal(
        StockDocument $document,
        StockDocumentLine $line,
        StockMovement $movement,
        Quantity $quantity,
    ): bool {
        $receipt = $document->type === StockDocumentType::Receipt;
        $expectedType = $receipt ? StockMovementType::Receipt : StockMovementType::Issue;
        $expectedDelta = $receipt ? $quantity->toDecimal() : '-'.$quantity->toDecimal();

        return $movement->stock_document_id === $document->id
            && $movement->stock_document_line_id === $line->id
            && $movement->product_id === $line->product_id
            && $movement->warehouse_id === $document->warehouse_id
            && $movement->unit === $line->unit
            && $movement->type === $expectedType
            && $movement->quantity_delta === $expectedDelta
            && $movement->actor_id === $document->posted_by
            && $document->posted_at !== null
            && $movement->occurred_at->equalTo($document->posted_at)
            && $movement->reversal_id === null
            && $movement->reverses_movement_id === null
            && $line->product_sku_snapshot !== null
            && $line->product_name_snapshot !== null;
    }
}
