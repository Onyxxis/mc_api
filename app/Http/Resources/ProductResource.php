<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Product */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'unit_price' => (string) $this->unit_price,
            'category_id' => $this->category_id, 'category' => $this->category?->name,
            'is_active' => $this->is_active, 'has_photo' => $this->photo_path !== null,
            'updated_at' => $this->updated_at,
        ];
    }
}
