<?php

namespace App\Models;

use App\Support\BelongsToShop;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class SyncPendingOperation extends Model
{
    use BelongsToShop, HasUuids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'business_date' => 'date:Y-m-d', 'resolved_at' => 'datetime'];
    }
}
