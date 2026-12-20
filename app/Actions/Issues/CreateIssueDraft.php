<?php

declare(strict_types=1);

namespace App\Actions\Issues;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\IssueDraftValidator;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class CreateIssueDraft
{
    public function __construct(
        private IssueDraftValidator $validator,
    ) {}

    /**
     * @param  array<mixed>  $lines
     */
    public function handle(
        User $actor,
        int $warehouseId,
        ?string $reason,
        ?string $externalReference,
        array $lines,
    ): StockDocument {
        return DB::transaction(function () use (
            $actor,
            $warehouseId,
            $reason,
            $externalReference,
            $lines,
        ): StockDocument {
            AdministratorContinuityLock::acquire();

            $warehouse = Warehouse::query()
                ->visibleTo($actor)
                ->whereKey($warehouseId)
                ->first();

            if ($warehouse === null) {
                throw new AuthorizationException;
            }

            Gate::forUser($actor)
                ->authorize('create', [StockDocument::class, $warehouse]);

            $data = $this->validator->validate(
                $warehouseId,
                $reason,
                $externalReference,
                $lines,
            );

            $document = new StockDocument;
            $document->forceFill([
                'type' => StockDocumentType::Issue,
                'status' => StockDocumentStatus::Draft,
                'lock_version' => 1,
                'warehouse_id' => $data['warehouse_id'],
                'supplier_id' => null,
                'reason' => $data['reason'],
                'created_by' => $actor->getKey(),
                'external_reference' => $data['external_reference'],
            ])
                ->save();

            foreach ($data['lines'] as $line) {
                $document->lines()
                    ->make()
                    ->forceFill($line)
                    ->save();
            }

            return $document->load('lines');
        }, 3);
    }
}
