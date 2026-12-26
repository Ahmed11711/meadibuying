<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Sale extends Model
{
    public const NEW_SALES = ['full', 'installment'];

    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['phone_key'];

    protected function casts(): array
    {
        return ['name' => 'encrypted', 'phone' => 'encrypted', 'issues' => 'array', 'price' => 'float'];
    }

    public function scopeBetween(Builder $q, string $since, string $until): void
    {
        $q->whereBetween('date', [$since, $until]);
    }
}
