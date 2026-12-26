<?php

namespace App\Http\Controllers;

use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Models\SyncRun;
use App\Services\Dashboard\AdsReport;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use App\Services\Meta\MetaSync;
use App\Services\Meta\SyncPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
        ]);
        $level = $data['level'] ?? 'campaign';
        $adset = $level === 'ad' ? ($data['adset'] ?? null) : null;
        $campaign = $level === 'campaign' ? null : ($data['campaign'] ?? null);

        return Inertia::render('Ads', [
            'filters' => compact('level', 'campaign', 'adset', 'since', 'until') + ['today' => MetaSync::today($s)->toDateString()],
            'crumbs' => MetaEntity::whereIn('id', array_filter([$campaign, $adset]))->pluck('name', 'id'),
            'configured' => $s->metaReady() || MetaEntity::exists(),
            'account' => $s->meta_account,
            'report' => fn () => (new AdsReport($s))->rows($level, $since, $until, $campaign, $adset),
            'sync' => fn () => $this->syncState($s),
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
        ]);
    }

    public function preview(Request $request, MetaEntity $entity)
    {
        $format = $request->validate(['format' => ['required', Rule::in(self::PREVIEW_FORMATS)]])['format'];
        $s = IntegrationSetting::current();
        abort_unless($entity->level === 'ad' && $entity->account_id === $s->meta_account_id, 404);
        try {
            // المعاينة صالحة 24 ساعة عند Meta.
            $src = Cache::remember("preview:{$entity->id}:$format", now()->addHours(12), function () use ($s, $entity, $format) {
                $body = MetaClient::fromSettings($s)->get("{$entity->id}/previews", ['ad_format' => $format])['data'][0]['body'] ?? '';
                $src = preg_match('/<iframe[^>]+src="([^"]+)"/i', $body, $m) ? html_entity_decode($m[1]) : null;
                $url = $src ? parse_url($src) : [];

                // مش بنعرض HTML جاي من برة، بس رابط فيسبوك نفسه.
                return ($url['scheme'] ?? '') === 'https' && preg_match('/(^|\.)facebook\.com$/', $url['host'] ?? '') ? $src : null;
            });
        } catch (MetaApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $src ? response()->json(['src' => $src]) : response()->json(['message' => 'مفيش معاينة للإعلان ده بالشكل ده.'], 422);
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
            'error' => $last?->status === 'failed' ? $last->error : null,
            'warnings' => $last?->warnings ?? [],
        ];
    }

    private function range(Request $request, IntegrationSetting $s): array
    {
        $data = $request->validate(['since' => 'nullable|date_format:Y-m-d', 'until' => 'nullable|date_format:Y-m-d|after_or_equal:since']);
        $today = MetaSync::today($s);
        $until = $data['until'] ?? $today->toDateString();
        $since = $data['since'] ?? CarbonImmutable::parse($until)->subDays(6)->toDateString();

        return [min($since, $until), $until];
    }
}
