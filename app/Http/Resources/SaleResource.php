<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Sale */
class SaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'user_id' => $this->user_id, 'author' => $this->whenLoaded('user', fn () => $this->user->name),
            'product_id' => $this->product_id, 'label' => $this->label,
            'quantity' => (string) $this->quantity, 'unit_price' => (string) $this->unit_price, 'amount' => (string) $this->amount,
            'sale_date' => $this->sale_date->toDateString(), 'kind' => $this->kind, 'source' => $this->source,
            'status' => $this->status, 'note' => $this->note, 'recorded_at' => $this->recorded_at,
            'cancelled_at' => $this->cancelled_at, 'cancel_reason' => $this->cancel_reason, 'version' => $this->version,
        ];
    }
}
