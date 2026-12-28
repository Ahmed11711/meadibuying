<?php

namespace App\Services\Meta;

use App\Jobs\RunSyncStep;
use App\Models\IntegrationSetting;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SyncPlanner
{
    /** بيبدأ مزامنة، أو يرجّع الشغالة لو فيه واحدة. */
    public function start(string $kind): ?SyncRun
    {
        $settings = IntegrationSetting::current();
        if (! $settings->metaReady()) {
            return null;
        }

        return Cache::lock('meta:sync:start', 10)->block(5, function () use ($settings, $kind) {
            $account = $settings->meta_account_id;
            if ($active = SyncRun::where('account_id', $account)->alive()->latest('id')->first()) {
                return $active;
            }
            SyncRun::where('account_id', $account)->whereIn('status', SyncRun::ACTIVE)
                ->update(['status' => 'failed', 'error' => 'المزامنة وقفت من غير ما تكمل.', 'finished_at' => now()]);

            // أول مرة على الحساب لازم تجيب التاريخ القديم، حتى لو الزرار هو اللي بدأها.
            if ($kind !== 'nightly' && ! SyncRun::where('account_id', $account)->where('kind', 'backfill')->whereIn('status', ['done', 'partial'])->exists()) {
                $kind = 'backfill';
            }
            $run = SyncRun::create([
                'account_id' => $account,
                'kind' => $kind,
                'steps' => $this->steps($kind, MetaSync::today($settings), $this->extrasMissing($account, MetaSync::today($settings))),
            ]);
            RunSyncStep::dispatch($run->id, 0);

            return $run;
        });
    }

    public function steps(string $kind, CarbonImmutable $today, bool $allExtras = false): array
    {
        $full = in_array($kind, ['nightly', 'backfill'], true);
        $days = max(1, (int) config('ads.meta.'.match ($kind) {
            'nightly' => 'nightly_days', 'backfill' => 'backfill_days', default => 'hourly_days',
        }));
        $steps = [['account']];
        foreach (['campaign', 'adset', 'ad'] as $level) {
            $steps[] = ['structure', $level, $full];
        }
        foreach (['campaign' => 30, 'adset' => 30, 'ad' => 7] as $level => $size) {
            foreach ($this->ranges($today, $days, $size) as [$s, $u]) {
                $steps[] = ['insights', $level, $s, $u];
            }
        }
        foreach ($this->ranges($today, $allExtras ? max($days, (int) config('ads.meta.backfill_days')) : $days, 7) as [$s, $u]) {
            $steps[] = ['extras', $s, $u];
        }
        foreach (array_keys(MetaSync::BREAKDOWNS) as $kindName) {
            foreach ($this->ranges($today, $days, 7) as [$s, $u]) {
                $steps[] = ['breakdown', $kindName, $s, $u];
            }
        }

        return $steps;
    }

    /** حساب متزامن من قبل المؤشرات الإضافية: التاريخ القديم محتاج يتجاب مرة. */
    private function extrasMissing(string $account, CarbonImmutable $today): bool
    {
        $from = $today->subDays((int) config('ads.meta.backfill_days') - 1)->toDateString();
        $first = fn ($q) => ($d = $q->where('account_id', $account)->where('date', '>=', $from)->min('date')) ? substr($d, 0, 10) : null;
        $daily = $first(DB::table('insights_daily')->where('level', 'ad'));
        $extras = $first(DB::table('ad_extras_daily'));

        return $daily !== null && ($extras === null || $extras > $daily);
    }

    /** من الأحدث للأقدم، عشان الأيام المهمة تظهر الأول. */
    private function ranges(CarbonImmutable $today, int $days, int $size): array
    {
        $out = [];
        for ($end = 0; $end < $days; $end += $size) {
            $out[] = [
                $today->subDays(min($days, $end + $size) - 1)->toDateString(),
                $today->subDays($end)->toDateString(),
            ];
        }

        return $out;
    }
}
