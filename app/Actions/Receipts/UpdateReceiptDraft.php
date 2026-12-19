<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Locks\AdministratorContinuityLock;
use App\Support\ReceiptDraftValidator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final readonly class UpdateReceiptDraft
{
    public function __construct(
        private ReceiptDraftValidator $validator,
    ) {}

    /**
     * @param  array<mixed>  $lines
     */
    public function handle(
        User $actor,
        StockDocument $document,
        int $expectedVersion,
        int $warehouseId,
        int $supplierId,
        ?string $externalReference,
        array $lines,
    ): StockDocument {
        return DB::transaction(function () use (
            $actor,
            $document,
            $expectedVersion,
            $warehouseId,
            $supplierId,
            $externalReference,
            $lines,
        ): StockDocument {
            AdministratorContinuityLock::acquire();

            $locked = StockDocument::query()
                ->visibleTo($actor)
                ->whereKey($document->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new AuthorizationException;
            }

            Gate::forUser($actor)
                ->authorize('update', $locked);

            if ($locked->status !== StockDocumentStatus::Draft) {
                throw ValidationException::withMessages([
                    'document' => 'Only draft documents can be updated.',
                ]);
            }

            if ($locked->type !== StockDocumentType::Receipt) {
                throw ValidationException::withMessages([
                    'document' => 'Only receipt documents can be updated.',
                ]);
            }

            if ($locked->lock_version !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'lock_version' => 'The document was modified by someone else. Reload and try again.',
                ]);
            }

            $newWarehouse = Warehouse::query()
                ->visibleTo($actor)
                ->whereKey($warehouseId)
                ->first();

            if ($newWarehouse === null) {
                throw new AuthorizationException;
            }

            Gate::forUser($actor)
                ->authorize('create', [StockDocument::class, $newWarehouse]);

            $data = $this->validator->validate(
                $warehouseId,
                $supplierId,
                $externalReference,
                $lines,
            );

            $locked->forceFill([
                'warehouse_id' => $data['warehouse_id'],
                'supplier_id' => $data['supplier_id'],
                'external_reference' => $data['external_reference'],
                'lock_version' => $locked->lock_version + 1,
            ])
                ->save();

            $locked->lines()
                ->delete();

            foreach ($data['lines'] as $line) {
                $locked->lines()
                    ->make()
                    ->forceFill($line)
                    ->save();
            }

            return $locked->load('lines');
        }, 3);
    }
}
