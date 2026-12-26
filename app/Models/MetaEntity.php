<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetaEntity extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'targeting' => 'array',
            'creative' => 'array',
            'issues' => 'array',
            'daily_budget' => 'float',
            'lifetime_budget' => 'float',
            'start_time' => 'datetime',
            'end_time' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }
}
