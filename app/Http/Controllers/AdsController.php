<?php

namespace App\Http\Controllers;

use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Models\SyncRun;
use App\Services\Dashboard\AdsReport;
use App\Services\Dashboard\VideoReport;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use App\Services\Meta\MetaSync;
use App\Services\Meta\SyncPlanner;
use App\Services\Sales\CodeMatcher;
use App\Services\Sales\SalesReport;
use App\Support\Prefs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AdsController extends Controller
{
    /** صيغ المعاينة من AdPreview::AdFormat في الـ SDK الرسمي. */
    public const PREVIEW_FORMATS = ['MOBILE_FEED_STANDARD', 'FACEBOOK_REELS_MOBILE', 'FACEBOOK_STORY_MOBILE', 'INSTAGRAM_STANDARD', 'INSTAGRAM_STORY', 'INSTAGRAM_REELS'];

    public function index(Request $request)
    {
        $s = IntegrationSetting::current();
        [$since, $until] = $this->range($request, $s);
        $data = $request->validate([
            'level' => ['nullable', Rule::in(['campaign', 'adset', 'ad'])],
            'campaign' => 'nullable|string|max:32',
            'adset' => 'nullable|string|max:32',
            'course' => 'nullable|string|max:200',
        ]);
        $course = $data['course'] ?? null;
        $level = $data['level'] ?? 'campaign';
        $adset = $level === 'ad' ? ($data['adset'] ?? null) : null;
        $campaign = $level === 'campaign' ? null : ($data['campaign'] ?? null);

        return Inertia::render('Ads', [
            'filters' => compact('level', 'campaign', 'adset', 'since', 'until', 'course') + ['today' => MetaSync::today($s)->toDateString()],
            'crumbs' => MetaEntity::whereIn('id', array_filter([$campaign, $adset]))->pluck('name', 'id'),
            'configured' => $s->metaReady() || MetaEntity::exists(),
            'account' => $s->meta_account,
            'formats' => self::PREVIEW_FORMATS,
            'hasSales' => DB::table('sales')->exists(),
            'report' => fn () => (new AdsReport($s))->rows($level, $since, $until, $campaign, $adset, $course),
            'courses' => fn () => collect(SalesReport::courses())->map(fn ($names) => $names[0]),
            'views' => fn () => DB::table('saved_views')->where('user_id', $request->user()->id)->orderBy('name')->get(['id', 'name', 'config'])->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'config' => json_decode($v->config, true)]),
            'hasTarget' => Prefs::rules()['target_cpa'] !== null,
            'unlinked' => fn () => $this->unlinked($s, $since, $until),
            'sync' => fn () => $this->syncState($s),
        ]);
    }

    public function videos(Request $request)
    {
        $s = IntegrationSetting::current();
        [$since, $until] = $this->range($request, $s);
        $by = $request->validate(['campaign' => 'nullable|string|max:32', 'adset' => 'nullable|string|max:32', 'slice' => ['nullable', 'string', 'max:220', 'regex:/^(age_gender|placement|region)\|/']])
            + ['campaign' => null, 'adset' => null, 'slice' => null];
        $videos = new VideoReport($s);

        return Inertia::render('Videos', [
            'filters' => compact('since', 'until') + ['today' => MetaSync::today($s)->toDateString()] + $by,
            'account' => $s->meta_account,
            'formats' => self::PREVIEW_FORMATS,
            'hasSales' => DB::table('sales')->exists(),
            'report' => fn () => $videos->build($since, $until, $by),
            'options' => fn () => $videos->options($since, $until),
        ]);
    }

    public function show(Request $request, MetaEntity $entity)
    {
        $s = IntegrationSetting::current();
        abort_unless($entity->account_id === $s->meta_account_id, 404);
        [$since, $until] = $this->range($request, $s);

        return Inertia::render('Detail', [
            'filters' => compact('since', 'until') + ['today' => MetaSync::today($s)->toDateString()],
            'account' => $s->meta_account,
            'data' => fn () => (new AdsReport($s))->detail($entity, $since, $until),
            'formats' => self::PREVIEW_FORMATS,
            'tagOptions' => InsightsController::tagOptions(),
        ]);
    }

    /** أكواد ليها أوردرات ومش مربوطة: القرارات ممكن تظلم إعلاناتها. */
    private function unlinked(IntegrationSetting $s, string $since, string $until): int
    {
        $matcher = new CodeMatcher((string) $s->meta_account_id);

        return SalesReport::byCode($since, $until)->filter(fn ($r) => in_array($matcher->match($r->code_key)['status'], ['none', 'ambiguous'], true))->count();
    }

    public function preview(Request $request, MetaEntity $entity)
    {
        $format = $request->validate(['format' => ['required', Rule::in(self::PREVIEW_FORMATS)]])['format'];
        $s = IntegrationSetting::current();
        abort_unless($entity->level === 'ad' && $entity->account_id === $s->meta_account_id, 404);
        try {
            // المعاينة صالحة 24 ساعة عند Meta.
            $preview = Cache::remember("preview2:{$entity->id}:$format", now()->addHours(12), function () use ($s, $entity, $format) {
                $body = MetaClient::fromSettings($s)->get("{$entity->id}/previews", ['ad_format' => $format])['data'][0]['body'] ?? '';
                $src = preg_match('/<iframe[^>]+src="([^"]+)"/i', $body, $m) ? html_entity_decode($m[1]) : null;
                $url = $src ? parse_url($src) : [];

                // مش بنعرض HTML جاي من برة، بس رابط فيسبوك نفسه.
                if (($url['scheme'] ?? '') !== 'https' || ! preg_match('/(^|\.)facebook\.com$/', $url['host'] ?? '')) {
                    return null;
                }
                $size = fn ($k, $default) => preg_match('/<iframe[^>]+\b'.$k.'="(\d{2,4})"/i', $body, $m) ? (int) $m[1] : $default;

                return ['src' => $src, 'width' => $size('width', 340), 'height' => $size('height', 650)];
            });
        } catch (MetaApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $preview ? response()->json($preview) : response()->json(['message' => 'مفيش معاينة للإعلان ده بالشكل ده.'], 422);
    }

    public function sync(SyncPlanner $planner)
    {
        $run = $planner->start('manual');

        return back()->with('flash', $run
            ? ['ok' => true, 'text' => 'التحديث بدأ.']
            : ['ok' => false, 'text' => 'اربط حساب Meta من الإعدادات الأول.']);
    }

    private function syncState(IntegrationSetting $s): array
    {
        $runs = SyncRun::where('account_id', (string) $s->meta_account_id);
        $active = (clone $runs)->alive()->latest('id')->first();
        $last = (clone $runs)->whereNotIn('status', SyncRun::ACTIVE)->latest('id')->first();

        return [
            'active' => $active ? [
                'kind' => $active->kind, 'status' => $active->status, 'done' => $active->cursor, 'total' => count($active->steps),
                'resume_at' => $active->resume_at?->toIso8601String(),
            ] : null,
            'last_success' => (clone $runs)->whereIn('status', ['done', 'partial'])->latest('finished_at')->first()?->finished_at?->toIso8601String(),
            // فشل قديم ميظهرش طول ما فيه مزامنة أحدث شغالة
            'error' => ! $active && $last?->status === 'failed' ? $last->error : null,
            'error_at' => $last?->finished_at?->toIso8601String(),
            'worker' => $this->workerProblem($active),
            'warnings' => $last?->warnings ?? [],
        ];
    }

    /**
     * idle: شغل مستني من أكتر من دقيقة ومفيش worker ماسك حاجة. slow: خطوة بدأت ومتحركتش من 5 دقايق.
     */
    private function workerProblem(?SyncRun $active): ?string
    {
        if (config('queue.connections.'.config('queue.default').'.driver') !== 'database') {
            return null;
        }
        $jobs = fn () => DB::table(config('queue.connections.'.config('queue.default').'.table'));
        if (! $jobs()->whereNotNull('reserved_at')->exists()) {
            return $jobs()->where('available_at', '<', now()->subMinute()->timestamp)->exists() ? 'idle' : null;
        }

        return $active?->status === 'running' && $active->updated_at->lt(now()->subMinutes(5)) ? 'slow' : null;
    }
}
