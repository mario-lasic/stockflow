<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $this->canViewCatalog($user);
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Product $product): bool
    {
        return $this->canViewCatalog($user);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $this->canManageProducts($user);
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Product $product): bool
    {
        return $this->canManageProducts($user);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Product $product): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Product $product): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Product $product): bool
    {
        return false;
    }

    private function canViewCatalog(User $user): bool
    {
        return User::query()
            ->whereNotNull('email_verified_at')
            ->whereIsActive(true)
            ->whereKey($user->getKey())
            ->exists();
    }

    private function canManageProducts(User $user): bool
    {
        return User::query()
            ->whereIsActive(true)
            ->whereNotNull('email_verified_at')
            ->whereIn('role', [UserRole::Admin, UserRole::Manager])
            ->whereKey($user->getKey())
            ->exists();
    }

    public function archive(User $user, Product $product): bool
    {
        return $this->canChangeProductStatus($user);
    }

    public function reactivate(User $user, Product $product): bool
    {
        return $this->canChangeProductStatus($user);
    }

    private function canChangeProductStatus(User $user): bool
    {
        return User::query()
            ->eligibleAdministrators()
            ->whereKey($user->getKey())
            ->exists();
    }
}
