<?php

namespace App\Models;

use App\Support\BelongsToShop;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DayClosure extends Model
{
    use BelongsToShop, HasUuids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['business_date' => 'date:Y-m-d', 'closed_at' => 'datetime', 'reopened_at' => 'datetime'];
    }
}
