<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SyncRun extends Model
{
    public const ACTIVE = ['queued', 'running', 'waiting'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'warnings' => 'array',
            'resume_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** مزامنة شغالة فعلاً. اللي متحركتش من ساعتين تعتبر ميتة. */
    public function scopeAlive(Builder $q): void
    {
        $q->whereIn('status', self::ACTIVE)
            ->where(fn ($w) => $w->where('updated_at', '>', now()->subHours(2))->orWhere('resume_at', '>', now()));
    }
}
