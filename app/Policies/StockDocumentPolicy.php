<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\StockDocumentStatus;
use App\Enums\UserRole;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;

final class StockDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        $actor = $this->freshUser($user);

        return $actor !== null && $this->isEligible($actor);
    }

    public function view(User $user, StockDocument $document): bool
    {
        $actor = $this->freshUser($user);

        if ($actor === null) {
            return false;
        }

        $warehouseId = StockDocument::query()
            ->whereKey($document->getKey())
            ->value('warehouse_id');

        return $warehouseId !== null
            && $this->canSeeWarehouse($actor, (int) $warehouseId);
    }

    public function create(User $user, ?Warehouse $warehouse = null): bool
    {
        $actor = $this->freshUser($user);

        if ($actor === null) {
            return false;
        }

        if ($warehouse === null) {
            return Warehouse::query()
                ->visibleTo($actor)
                ->exists();
        }

        return $this->canSeeWarehouse($actor, (int) $warehouse->getKey());
    }

    public function update(User $user, StockDocument $document): bool
    {
        return $this->canModifyDraft($user, $document);
    }

    public function delete(User $user, StockDocument $document): bool
    {
        return $this->canModifyDraft($user, $document);
    }

    private function canModifyDraft(User $user, StockDocument $document): bool
    {
        $actor = $this->freshUser($user);

        $current = StockDocument::query()
            ->select(['id', 'warehouse_id', 'status', 'created_by'])
            ->whereKey($document->getKey())
            ->first();

        if ($actor === null || $current === null) {
            return false;
        }

        if ($current->status !== StockDocumentStatus::Draft) {
            return false;
        }

        if (! $this->canSeeWarehouse($actor, (int) $current->warehouse_id)) {
            return false;
        }

        return match ($actor->role) {
            UserRole::Admin, UserRole::Manager => true,
            UserRole::Operator => $current->created_by === $actor->id,
        };
    }

    private function freshUser(User $user): ?User
    {
        return User::query()
            ->whereKey($user->getKey())
            ->first();
    }

    private function isEligible(User $actor): bool
    {
        $isAdmin = User::query()
            ->eligibleAdministrators()
            ->whereKey($actor->getKey())
            ->exists();

        if ($isAdmin) {
            return true;
        }

        return in_array($actor->role, [UserRole::Manager, UserRole::Operator], true)
            && $actor->is_active
            && $actor->email_verified_at !== null;
    }

    private function canSeeWarehouse(User $actor, int $warehouseId): bool
    {
        return Warehouse::query()
            ->visibleTo($actor)
            ->whereKey($warehouseId)
            ->exists();
    }

    public function post(User $user, StockDocument $document): bool
    {
        return $this->view($user, $document);
    }

    public function reverse(User $user, StockDocument $document): bool
    {
        $actor = $this->freshUser($user);

        return $actor !== null
            && in_array($actor->role, [UserRole::Admin, UserRole::Manager], true)
            && StockDocument::query()
                ->visibleTo($actor)
                ->whereKey($document->getKey())
                ->exists();
    }
}
