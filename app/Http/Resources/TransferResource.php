<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Transfer */
class TransferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'user_id' => $this->user_id, 'author' => $this->whenLoaded('user', fn () => $this->user->name),
            'type_code' => $this->type_code, 'beneficiary_phone' => $this->beneficiary_phone, 'beneficiary_name' => $this->beneficiary_name,
            'operator_code' => $this->operator_code, 'amount' => (string) $this->amount, 'transfer_at' => $this->transfer_at,
            'business_date' => $this->business_date->toDateString(), 'status' => $this->status, 'note' => $this->note,
            'recorded_at' => $this->recorded_at, 'cancelled_at' => $this->cancelled_at, 'cancel_reason' => $this->cancel_reason,
            'version' => $this->version,
        ];
    }
}
