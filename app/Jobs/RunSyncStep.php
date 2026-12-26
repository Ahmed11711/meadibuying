<?php

namespace App\Jobs;

use App\Models\IntegrationSetting;
use App\Models\SyncRun;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaSync;
use App\Support\SecretScrubber;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Log;
use Throwable;

/** بينفذ خطوة واحدة ثم يجدول اللي بعدها، فالتوقف بسبب rate limit بيكمل من نفس المكان. */
class RunSyncStep implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 2;

    private const MAX_WAITS = 12;

    public function __construct(public int $runId, public int $step) {}

    public function handle(): void
    {
        $run = SyncRun::find($this->runId);
        if (! $run || $run->cursor !== $this->step || ! in_array($run->status, SyncRun::ACTIVE, true)) {
            return;
        }
        $settings = IntegrationSetting::current();
        if ($settings->meta_account_id !== $run->account_id) {
            $this->finish($run, 'failed', 'الحساب الإعلاني اتغير أثناء المزامنة.');

            return;
        }

        $run->update(['status' => 'running', 'resume_at' => null]);
        $delay = 0;
        try {
            $sync = new MetaSync($settings);
            [$name, $args] = [$run->steps[$this->step][0], array_slice($run->steps[$this->step], 1)];
            match ($name) {
                'account' => $sync->account(),
                'structure' => $sync->structure(...$args),
                'insights' => $sync->insights(...$args),
                'breakdown' => $sync->breakdown(...$args),
            };
            $delay = $sync->client()->cooldown();
        } catch (MetaApiException $e) {
            if ($e->type === 'rate' && $run->attempts < self::MAX_WAITS) {
                // backoff: اللي Meta طلبته، ويتضاعف مع كل محاولة ورا بعض لحد ساعة.
                $wait = min(3600, $e->retryAfter * 2 ** min(4, $run->attempts));
                $run->update(['status' => 'waiting', 'attempts' => $run->attempts + 1, 'resume_at' => now()->addSeconds($wait)]);
                self::dispatch($run->id, $this->step)->delay($wait);

                return;
            }
            // التقسيمات إضافية، لكن غلطة في الهيكل أو الأرقام توقف كل حاجة.
            if ($e->isFatal() || $e->type === 'rate' || $name !== 'breakdown') {
                $this->finish($run, 'failed', $e->getMessage());

                return;
            }
            $run->warnings = [...($run->warnings ?? []), 'تقسيم '.$args[0].' ('.$args[1].'): '.$e->getMessage()];
        }

        $next = $this->step + 1;
        $run->fill(['cursor' => $next, 'attempts' => 0]);
        if ($next >= count($run->steps)) {
            $this->finish($run, $run->warnings ? 'partial' : 'done');

            return;
        }
        $run->fill($delay ? ['status' => 'waiting', 'resume_at' => now()->addSeconds($delay)] : ['status' => 'running'])->save();
        self::dispatch($run->id, $next)->delay($delay ?: null);
    }

    public function failed(?Throwable $e): void
    {
        Log::error('Meta sync step crashed', ['run' => $this->runId, 'step' => $this->step, 'type' => $e ? $e::class : null]);
        if (($run = SyncRun::find($this->runId)) && in_array($run->status, SyncRun::ACTIVE, true)) {
            $this->finish($run, 'failed', self::explain($e));
        }
    }

    /** السبب يظهر على الشاشة من غير ما المستخدم يدور في اللوج. من غير الـ SQL لأن فيه بيانات الحملات. */
    private static function explain(?Throwable $e): string
    {
        if ($e instanceof MaxAttemptsExceededException) {
            return 'المزامنة اتقطعت أكتر من مرة، غالباً نافذة queue:work اتقفلت وهي شغالة. سيبها مفتوحة واضغط "حدّث الآن".';
        }
        $cause = $e instanceof QueryException ? ($e->getPrevious() ?? $e) : $e;
        $text = $cause ? class_basename($e).': '.mb_substr(SecretScrubber::scrub($cause->getMessage()), 0, 300) : 'سبب غير معروف';

        return "خطأ داخلي في الخطوة دي. التفاصيل: $text";
    }

    private function finish(SyncRun $run, string $status, ?string $error = null): void
    {
        $run->fill(['status' => $status, 'error' => $error ? mb_substr($error, 0, 1000) : null, 'resume_at' => null, 'finished_at' => now()])->save();
    }
}
