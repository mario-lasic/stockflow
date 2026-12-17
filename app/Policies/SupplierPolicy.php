<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Supplier;
use App\Models\User;

class SupplierPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canViewSuppliers($user);
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return $this->canViewSuppliers($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageSuppliers($user);
    }

    public function update(User $user, Supplier $supplier): bool
    {
        return $this->canManageSuppliers($user);
    }

    public function archive(User $user, Supplier $supplier): bool
    {
        return $this->canChangeSupplierStatus($user);
    }

    public function reactivate(User $user, Supplier $supplier): bool
    {
        return $this->canChangeSupplierStatus($user);
    }

    public function delete(User $user, Supplier $supplier): bool
    {
        return false;
    }

    public function restore(User $user, Supplier $supplier): bool
    {
        return false;
    }

    public function forceDelete(User $user, Supplier $supplier): bool
    {
        return false;
    }

    private function canViewSuppliers(User $user): bool
    {
        return User::query()
            ->whereKey($user->getKey())
            ->where('is_active', true)
            ->whereNotNull('email_verified_at')
            ->exists();
    }

    private function canManageSuppliers(User $user): bool
    {
        return User::query()
            ->whereIsActive(true)
            ->whereNotNull('email_verified_at')
            ->whereIn('role', [UserRole::Admin, UserRole::Manager])
            ->whereKey($user->getKey())
            ->exists();
    }

    private function canChangeSupplierStatus(User $user): bool
    {
        return User::query()
            ->eligibleAdministrators()
            ->whereKey($user->getKey())
            ->exists();
    }
}
