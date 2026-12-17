<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Warehouse;

class WarehousePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return User::query()
            ->whereKey($user->getKey())
            ->where('is_active', true)
            ->whereNotNull('email_verified_at')
            ->exists();
    }

    public function manage(User $user): bool
    {
        return User::query()
            ->eligibleAdministrators()
            ->whereKey($user->getKey())
            ->exists();
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Warehouse $warehouse): bool
    {
        return $warehouse->visibleTo($user)
            ->whereKey($warehouse->getKey())
            ->exists();
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->isEligibleAdministrator();
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Warehouse $warehouse): bool
    {
        return $user->isEligibleAdministrator();
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Warehouse $warehouse): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Warehouse $warehouse): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Warehouse $warehouse): bool
    {
        return false;
    }

    public function deactivate(User $user, Warehouse $warehouse): bool
    {
        return $user->isEligibleAdministrator();
    }

    public function reactivate(User $user, Warehouse $warehouse): bool
    {
        return $user->isEligibleAdministrator();
    }

    public function configureMinimumStock(User $user, Warehouse $warehouse): bool
    {
        return Warehouse::query()
            ->visibleTo($user)
            ->whereKey($warehouse->getKey())
            ->whereExists(
                User::query()
                    ->whereKey($user->getKey())
                    ->whereIn('users.role', [UserRole::Admin, UserRole::Manager])
                    ->select('users.id')
            )
            ->exists();
    }
}
