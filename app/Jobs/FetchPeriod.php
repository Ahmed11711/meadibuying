<?php

namespace App\Jobs;

use App\Models\InsightPeriod;
use App\Models\IntegrationSetting;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class FetchPeriod implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public int $periodId) {}

    public function handle(): void
    {
        $period = InsightPeriod::find($this->periodId);
        $settings = IntegrationSetting::current();
        if (! $period || $period->status !== 'pending' || $settings->meta_account_id !== $period->account_id) {
            return;
        }
        try {
            (new MetaSync($settings))->period($period);
        } catch (MetaApiException $e) {
            $period->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
        }
    }

    public function failed(?Throwable $e): void
    {
        InsightPeriod::whereKey($this->periodId)->update(['status' => 'failed', 'error' => 'خطأ داخلي']);
    }
}
