<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InsightPeriod extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime', 'fetched_at' => 'datetime'];
    }

    /** أرقام Meta بتفضل تتغير 28 يوم، وبعدها ثابتة. */
    public function isFresh(string $today): bool
    {
        if (! $this->fetched_at) {
            return false;
        }
        $until = substr((string) $this->until, 0, 10);
        if ($until >= $today) {
            return $this->fetched_at->gt(now()->subHour());
        }

        // لازم تكون اتجابت بعد ما الفترة استقرت، وإلا نجددها يومياً.
        return $this->fetched_at->gt(now()->subDay())
            || $this->fetched_at->toDateString() > date('Y-m-d', strtotime("$until +29 days"));
    }
}
