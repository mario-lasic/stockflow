<?php

declare(strict_types=1);

namespace App\Actions\Receipts;

use App\Enums\StockDocumentStatus;
use App\Enums\StockDocumentType;
use App\Models\StockDocument;
use App\Models\User;
use App\Support\Locks\AdministratorContinuityLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class DeleteReceiptDraft
{
    public function handle(
        User $actor,
        StockDocument $document,
        int $expectedVersion,
    ): void {
        DB::transaction(function () use ($actor, $document, $expectedVersion): void {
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
                ->authorize('delete', $locked);

            if ($locked->status !== StockDocumentStatus::Draft) {
                throw ValidationException::withMessages([
                    'document' => 'Only draft documents can be deleted.',
                ]);
            }

            if ($locked->type !== StockDocumentType::Receipt) {
                throw ValidationException::withMessages([
                    'document' => 'Only receipt documents can be deleted.',
                ]);
            }

            if ($locked->lock_version !== $expectedVersion) {
                throw ValidationException::withMessages([
                    'lock_version' => 'The document was modified by someone else. Reload and try again.',
                ]);
            }

            $locked->lines()
                ->delete();
            $locked->delete();
        }, 3);
    }
}
