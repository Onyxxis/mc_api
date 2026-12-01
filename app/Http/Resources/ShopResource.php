<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Shop */
class ShopResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'status' => $this->status->value, 'status_reason' => $this->status_reason,
            'currency' => $this->currency, 'timezone' => $this->timezone, 'phone' => $this->phone, 'address' => $this->address,
        ];
    }
}
