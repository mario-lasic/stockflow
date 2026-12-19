<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Enums\StockMovementType;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\Supplier;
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

final class PostReceipt
{
    public function handle(
        User $actor,
        StockDocument $document,
        int $expectedVersion,
    ): StockDocument {
        return DB::transaction(function () use ($actor, $document, $expectedVersion): StockDocument {
            AdministratorContinuityLock::acquire();

            $locked = StockDocument::query()
                ->visibleTo($actor)
                ->whereKey($document->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new AuthorizationException;
            }

            Gate::forUser($actor)->authorize('post', $locked);

            if ($locked->type !== StockDocumentType::Receipt) {
                throw ValidationException::withMessages([
                    'document' => 'Only receipt documents can be posted.',
                ]);
            }

            if ($locked->status !== StockDocumentStatus::Draft) {
                throw ValidationException::withMessages([
                    'document' => $locked->status === StockDocumentStatus::Posted
                        ? 'This document has already been posted.'
                        : 'This document has already been reversed.',
                ]);
            }

            if ($locked->lock_version !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'lock_version' => 'The document was modified by someone else. Reload and try again.',
                ]);
            }

            $warehouse = Warehouse::query()
                ->whereKey($locked->warehouse_id)
                ->first();

            if ($warehouse === null || ! $warehouse->is_active) {
                throw ValidationException::withMessages([
                    'warehouse_id' => 'The warehouse is inactive or missing.',
                ]);
            }

            $supplier = Supplier::query()
                ->whereKey($locked->supplier_id)
                ->first();

            if ($supplier === null || ! $supplier->is_active) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'The supplier is archived or missing.',
                ]);
            }

            $errors = [];

            $lines = $locked->lines()->orderBy('product_id')->get()->values();

            if ($lines->isEmpty()) {
                $errors['lines'] = 'A document without lines cannot be posted.';
            }

            $products = Product::query()
                ->whereIn('id', $lines->pluck('product_id'))
                ->get()
                ->keyBy('id');

            $prepared = [];

            foreach ($lines as $index => $line) {
                $product = $products->get($line->product_id);

                if ($product === null || ! $product->is_active) {
                    $errors["lines.$index.product_id"] = 'The product does not exist or is archived.';

                    continue;
                }

                if ($product->unit !== $line->unit) {
                    $errors["lines.$index.unit"] = 'The product unit of measure has changed.';

                    continue;
                }

                try {
                    $quantity = Quantity::fromString((string) $line->quantity, $line->unit);
                } catch (InvalidArgumentException $exception) {
                    $errors["lines.$index.quantity"] = $exception->getMessage();

                    continue;
                }

                if ($quantity->toDecimal() === '0.000') {
                    $errors["lines.$index.quantity"] = 'Quantity must be greater than zero.';

                    continue;
                }

                $prepared[$index] = [$line, $product, $quantity];
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $postedAt = now()->toImmutable();

            foreach ($prepared as $index => [$line, $product, $receiptQuantity]) {
                InventoryBalance::query()->insertOrIgnore([[
                    'product_id' => $line->product_id,
                    'warehouse_id' => $locked->warehouse_id,
                    'quantity' => '0.000',
                    'created_at' => $postedAt,
                    'updated_at' => $postedAt,
                ]]);

                $balance = InventoryBalance::query()
                    ->where('product_id', $line->product_id)
                    ->where('warehouse_id', $locked->warehouse_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                try {
                    $newQuantity = Quantity::fromString((string) $balance->quantity, $line->unit)
                        ->add($receiptQuantity);
                } catch (InvalidArgumentException|OverflowException $exception) {
                    throw ValidationException::withMessages([
                        "lines.$index.quantity" => $exception->getMessage(),
                    ]);
                }

                $balance->forceFill(['quantity' => $newQuantity->toDecimal()])->save();

                (new StockMovement)->forceFill([
                    'stock_document_id' => $locked->getKey(),
                    'stock_document_line_id' => $line->getKey(),
                    'product_id' => $line->product_id,
                    'warehouse_id' => $locked->warehouse_id,
                    'actor_id' => $actor->getKey(),
                    'type' => StockMovementType::Receipt,
                    'unit' => $line->unit,
                    'quantity_delta' => $receiptQuantity->toDecimal(),
                    'occurred_at' => $postedAt,
                ])->save();

                $line->forceFill([
                    'product_sku_snapshot' => $product->sku,
                    'product_name_snapshot' => $product->name,
                ])->save();
            }

            $locked->forceFill([
                'warehouse_code_snapshot' => $warehouse->code,
                'warehouse_name_snapshot' => $warehouse->name,
                'supplier_name_snapshot' => $supplier->name,
                'status' => StockDocumentStatus::Posted,
                'lock_version' => $locked->lock_version + 1,
                'posted_by' => $actor->getKey(),
                'posted_at' => $postedAt,
            ])->save();

            return $locked->load('lines');
        }, 3);
    }
}
