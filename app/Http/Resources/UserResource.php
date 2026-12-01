<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\User */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'role' => $this->role->value,
            'phone' => $this->phone,
            'email' => $this->email,
            'is_active' => $this->is_active,
            'must_change_password' => $this->must_change_password,
            'mfa_enabled' => $this->mfa_enabled,
            'locale' => $this->locale,
            'shop_id' => $this->shop_id,
            'permissions' => $this->permissionList(),
            'last_login_at' => $this->last_login_at,
        ];
    }
}
