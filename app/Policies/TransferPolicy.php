<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Transfer;
use App\Models\User;

class TransferPolicy
{
    private function employeeCanSee(User $user): bool
    {
        return $user->isEmployee() && ($user->hasPermission(Permission::TransfersCreate) || $user->hasPermission(Permission::TransfersEdit));
    }

    public function viewAny(User $user): bool
    {
        return $user->isOwner() || $this->employeeCanSee($user);
    }

    public function view(User $user, Transfer $transfer): bool
    {
        if ($user->shop_id !== $transfer->shop_id) {
            return false;
        }

        return $user->isOwner() || ($transfer->user_id === $user->id && $this->employeeCanSee($user));
    }
}
