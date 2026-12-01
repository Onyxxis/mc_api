<?php

namespace App\Models;

use App\Support\BelongsToShop;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ClosureEvent extends Model
{
    use BelongsToShop, HasUuids;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['business_date' => 'date:Y-m-d', 'snapshot' => 'array', 'created_at' => 'datetime'];
    }
}
