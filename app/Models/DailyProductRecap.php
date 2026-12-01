<?php

namespace App\Models;

use App\Support\BelongsToShop;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DailyProductRecap extends Model
{
    use BelongsToShop, HasUuids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['sale_date' => 'date:Y-m-d', 'discrepancy' => 'boolean'];
    }
}
