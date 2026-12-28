<?php

namespace App\Services\Dashboard;

use App\Jobs\FetchPeriod;
use App\Models\InsightPeriod;
use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Services\Meta\ExtrasParser;
use App\Services\Meta\MetaSync;
use App\Services\Sales\CodeMatcher;
use App\Support\Prefs;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AdsReport
{
    private const SUMS = ['spend', 'impressions', 'link_clicks', 'conversations', 'purchases', 'video_3s', 'thruplays', 'video_p25', 'video_p50', 'video_p75', 'video_p100'];

    private string $account;

    private ?CodeMatcher $matcher = null;

    private const NO_SALES = ['orders' => 0, 'installments' => 0, 'collected' => 0.0];

    public function __construct(private readonly IntegrationSetting $settings)
    {
        $this->account = (string) $settings->meta_account_id;
    }

    /** صفوف مستوى معين في فترة معينة، مع فلتر بالحملة أو المجموعة. */
    public function rows(string $level, string $since, string $until, ?string $campaignId = null, ?string $adsetId = null, ?string $course = null, bool $withPeriod = true, array $always = []): array
    {
        $entities = MetaEntity::where('account_id', $this->account)->where('level', $level)
            ->when($campaignId, fn ($q) => $q->where('campaign_id', $campaignId))
            ->when($adsetId, fn ($q) => $q->where('adset_id', $adsetId))
            ->get()->keyBy('id');

        $metrics = $this->sums($level, $since, $until);
        $none = ['daily' => false, 'rows' => [], 'status' => 'ready', 'error' => null];
        $period = $withPeriod ? $this->period($level, $since, $until) : $none;
        $parents = $level === 'campaign' ? collect() : MetaEntity::where('account_id', $this->account)
            ->whereIn('level', ['campaign', 'adset'])->get(['id', 'name', 'daily_budget', 'lifetime_budget', 'start_time', 'targeting'])->keyBy('id');

        $sales = $this->matcher()->totals($level, $since, $until, $course);
        $tags = $level === 'ad' ? DB::table('ad_tags')->get()->groupBy('ad_id') : collect();
        $rules = $course || ! $this->hasSales() ? null : Prefs::rules();

        $rows = $entities
            // المؤرشف والمحذوف يظهروا بس لو صرفوا في الفترة.
            // فلتر الكورس: بس الإعلانات اللي باعت الكورس ده.
            ->filter(fn ($e) => ! $course || isset($sales[$e->id]))
            ->filter(fn ($e) => in_array($e->id, $always, true) || isset($metrics[$e->id]) || isset($sales[$e->id]) || ! in_array($e->effective_status, ['ARCHIVED', 'DELETED', null], true))
            ->map(function (MetaEntity $e) use ($parents, $metrics, $period, $sales, $tags, $rules) {
                $row = $this->full($e, $parents, $metrics[$e->id] ?? null, $period, $sales[$e->id] ?? self::NO_SALES, $rules);
                $row['tags'] = ($tags[$e->id] ?? collect())->pluck('value', 'kind');

                return $row;
            })
            ->values()->all();

        // إجمالي الوصول رقم مستقل من Meta، مش مجموع الصفوف، لأن نفس الشخص بيشوف أكتر من إعلان.
        [$parentLevel, $parentId] = $adsetId ? ['adset', $adsetId] : ($campaignId ? ['campaign', $campaignId] : ['account', $this->account]);
        $total = $withPeriod ? $this->period($parentLevel, $since, $until) : $none;

        return [
            'rows' => $rows,
            'total' => ['reach' => $total['rows'][$parentId]['reach'] ?? null, 'frequency' => $total['rows'][$parentId]['frequency'] ?? null],
            'period' => [
                'pending' => $period['status'] === 'pending' || $total['status'] === 'pending',
                'error' => $period['error'] ?? $total['error'],
            ],
        ];
    }

    public function detail(MetaEntity $e, string $since, string $until): array
    {
        $period = $this->period($e->level, $since, $until);
        $parents = MetaEntity::whereIn('id', array_filter([$e->campaign_id, $e->adset_id]))->get()->keyBy('id');
        $row = $this->sums($e->level, $since, $until, $e->id)[$e->id] ?? null;

        $sales = $this->matcher()->totals($e->level, $since, $until)[$e->id] ?? self::NO_SALES;
        $entity = $this->full($e, $parents, $row, $period, $sales, $this->hasSales() ? Prefs::rules() : null);

        $daily = DB::table('insights_daily')->where('entity_id', $e->id)->whereBetween('date', [$since, $until])->orderBy('date')
            ->get(['date', 'spend', 'impressions', 'link_clicks', 'conversations', 'purchases'])
            ->map(fn ($d) => ['date' => substr($d->date, 0, 10), 'spend' => (float) $d->spend, 'conversations' => (int) $d->conversations, 'impressions' => (int) $d->impressions])->all();

        return [
            'entity' => $entity + ['level' => $e->level, 'end' => $e->end_time?->toIso8601String()],
            'funnel' => Metrics::funnel($entity, $this->average($since, $until, $entity['video_3s'] !== null)),
            'tags' => DB::table('ad_tags')->where('ad_id', $e->id)->pluck('value', 'kind'),
            'notes' => DB::table('ad_notes')->leftJoin('users', 'users.id', '=', 'ad_notes.user_id')->where('entity_id', $e->id)
                ->orderByDesc('date')->orderByDesc('ad_notes.id')->limit(100)->get(['ad_notes.id', 'date', 'body', 'user_id', 'users.name'])
                ->map(fn ($n) => ['id' => $n->id, 'date' => substr($n->date, 0, 10), 'body' => $n->body, 'user' => $n->name, 'mine' => $n->user_id === auth()->id()]),
            'daily' => $daily,
            'breakdowns' => $this->breakdowns($e, $since, $until),
            'changes' => $this->changes($e),
            'period' => ['pending' => $period['status'] === 'pending', 'error' => $period['error']],
        ];
    }

    public function hasSales(): bool
    {
        return DB::table('sales')->exists();
    }

    private function matcher(): CodeMatcher
    {
        return $this->matcher ??= new CodeMatcher($this->account);
    }

    private function full(MetaEntity $e, Collection $parents, ?object $m, array $period, array $sales, ?array $rules): array
    {
        $row = $this->present($e, $parents) + $this->metrics($m, $period['rows'][$e->id] ?? null, $period['daily']) + $sales;
        $row += Metrics::derive($row);
        $row['decision'] = $rules && $e->effective_status === 'ACTIVE' ? Metrics::decide($row, $rules) : null;

        return $row;
    }

    /** مجموع إعلانات الحساب من نفس النوع (فيديو أو صورة)، كمرجع للقمع. */
    private function average(string $since, string $until, bool $video): array
    {
        $ads = $this->sums('ad', $since, $until)->filter(fn ($r) => ($r->video_3s !== null) === $video);
        $sales = $this->matcher()->totals('ad', $since, $until);
        $out = ['orders' => array_sum(array_column(array_intersect_key($sales, $ads->all()), 'orders'))];
        foreach (['impressions', 'video_3s', 'thruplays', 'conversations'] as $k) {
            $out[$k] = (int) $ads->sum($k);
        }

        return $out;
    }

    private function sums(string $level, string $since, string $until, ?string $id = null): Collection
    {
        $q = DB::table('insights_daily')->where('account_id', $this->account)->where('level', $level)
            ->whereBetween('date', [$since, $until])->when($id, fn ($q) => $q->where('entity_id', $id))
            ->groupBy('entity_id')->select('entity_id');
        foreach (self::SUMS as $c) {
            $q->selectRaw("SUM($c) as $c");
        }
        // صالحة للعرض فقط لما الفترة يوم واحد.
        $q->selectRaw('MAX(reach) as day_reach, MAX(avg_watch) as day_watch');

        return $q->get()->keyBy('entity_id');
    }

    /**
     * قيم الفترة اللي مينفعش تتجمع. بترجّع الموجود، ولو ناقص أو قديم بتطلبه في الخلفية.
     */
    private function period(string $level, string $since, string $until): array
    {
        if ($since === $until && $level !== 'account') {
            return ['daily' => true, 'rows' => [], 'status' => 'ready', 'error' => null];
        }
        $key = ['account_id' => $this->account, 'level' => $level, 'since' => $since, 'until' => $until];
        $p = InsightPeriod::where($key)->first();

        if ($this->settings->metaReady()) {
            $stuck = $p?->status === 'pending' && $p->requested_at?->lt(now()->subMinutes(20));
            $retry = $p?->status === 'failed' && $p->requested_at?->lt(now()->subMinutes(5));
            $stale = $p?->status === 'ready' && ! $p->isFresh(MetaSync::today($this->settings)->toDateString());
            if (! $p || $stuck || $retry || $stale) {
                $p = InsightPeriod::updateOrCreate($key, ['status' => 'pending', 'requested_at' => now()]);
                FetchPeriod::dispatch($p->id);
                $p->refresh();
            }
        }

        return [
            'daily' => false,
            'rows' => $p ? DB::table('insight_period_rows')->where('insight_period_id', $p->id)->get()
                ->mapWithKeys(fn ($r) => [$r->entity_id => (array) $r])->all() : [],
            'status' => $p->status ?? 'ready',
            'error' => $p->error ?? null,
        ];
    }

    private function metrics(?object $m, ?array $p, bool $daily): array
    {
        $int = fn ($v) => $v === null ? null : (int) $v;
        $impressions = (int) ($m->impressions ?? 0);
        $spend = (float) ($m->spend ?? 0);
        $reach = $daily ? $int($m->day_reach ?? null) : $int($p['reach'] ?? null);
        $watch = $daily ? ($m->day_watch ?? null) : ($p['avg_watch'] ?? null);

        return [
            'spend' => $spend,
            'impressions' => $impressions,
            'reach' => $reach,
            'frequency' => $daily ? Metrics::div($impressions, $reach) : (isset($p['frequency']) ? (float) $p['frequency'] : null),
            'cpm' => Metrics::div($spend * 1000, $impressions),
            'link_clicks' => (int) ($m->link_clicks ?? 0),
            'link_ctr' => Metrics::div(($m->link_clicks ?? 0) * 100, $impressions),
            'conversations' => (int) ($m->conversations ?? 0),
            'purchases' => (int) ($m->purchases ?? 0),
            'video_3s' => $int($m->video_3s ?? null),
            'thruplays' => $int($m->thruplays ?? null),
            'video_p25' => $int($m->video_p25 ?? null),
            'video_p50' => $int($m->video_p50 ?? null),
            'video_p75' => $int($m->video_p75 ?? null),
            'video_p100' => $int($m->video_p100 ?? null),
            'avg_watch' => $watch === null ? null : (float) $watch,
            'unique_clicks' => $int($p['unique_clicks'] ?? null),
        ] + array_map(fn ($k) => $p[$k] ?? null, array_combine(ExtrasParser::RANKINGS, ExtrasParser::RANKINGS));
    }

    private function present(MetaEntity $e, Collection $parents): array
    {
        $campaign = $parents[$e->campaign_id] ?? null;
        $adset = $parents[$e->adset_id] ?? null;
        // الميزانية ممكن تكون على الحملة أو المجموعة.
        $owner = collect(['self' => $e, 'adset' => $adset, 'campaign' => $campaign])->first(fn ($x) => $x && ($x->daily_budget || $x->lifetime_budget));

        return [
            'id' => $e->id,
            'name' => $e->name,
            'status' => $e->effective_status,
            'campaign' => $campaign ? ['id' => $campaign->id, 'name' => $campaign->name] : null,
            'adset' => $adset ? ['id' => $adset->id, 'name' => $adset->name] : null,
            'budget' => $owner ? [
                'amount' => $owner->daily_budget ?? $owner->lifetime_budget,
                'type' => $owner->daily_budget ? 'daily' : 'lifetime',
                'from' => $owner === $e ? null : ($owner === $adset ? 'adset' : 'campaign'),
            ] : null,
            // إعلان جوه مجموعة لسه مبدأتش: البداية الفعلية هي بداية المجموعة.
            'start' => ($e->level === 'ad' && $adset?->start_time?->gt($e->start_time ?? 0) ? $adset->start_time : $e->start_time)?->toIso8601String(),
            'thumb' => $e->creative['thumbnail_url'] ?? $e->creative['image_url'] ?? null,
            'is_video' => isset($e->creative['video_id']),
            'copy' => $e->level === 'ad' ? [
                'title' => $e->creative['title'] ?? null,
                'body' => $e->creative['body'] ?? null,
                'post' => self::postUrl($e->creative['effective_object_story_id'] ?? null),
                'instagram' => str_starts_with($e->creative['instagram_permalink_url'] ?? '', 'https://') ? $e->creative['instagram_permalink_url'] : null,
            ] : null,
            'preview_link' => $e->preview_link,
            'issues' => $e->issues ?? [],
            'targeting' => ($t = $e->level === 'adset' ? $e->targeting : ($e->level === 'ad' ? $adset?->targeting : null)) ? Targeting::summary($t) : null,
        ];
    }

    /** effective_object_story_id شكله pageid_postid. */
    private static function postUrl(?string $id): ?string
    {
        return $id && preg_match('/^\d+_\d+$/', $id) ? "https://www.facebook.com/$id" : null;
    }

    private function breakdowns(MetaEntity $e, string $since, string $until): array
    {
        $ads = $e->level === 'ad' ? [$e->id] : MetaEntity::where('level', 'ad')->where("{$e->level}_id", $e->id)->pluck('id');
        $q = DB::table('insight_breakdowns')->whereIn('ad_id', $ads)->whereBetween('date', [$since, $until])
            ->groupBy('kind', 'key1', 'key2')->select('kind', 'key1', 'key2');
        foreach (['spend', 'impressions', 'link_clicks', 'conversations', 'purchases', 'video_3s', 'thruplays'] as $c) {
            $q->selectRaw("SUM($c) as $c");
        }

        return $q->orderByDesc('spend')->get()->map(fn ($r) => [
            'kind' => $r->kind, 'key1' => $r->key1, 'key2' => $r->key2,
            'spend' => (float) $r->spend, 'impressions' => (int) $r->impressions, 'link_clicks' => (int) $r->link_clicks,
            'conversations' => (int) $r->conversations, 'purchases' => (int) $r->purchases,
            'video_3s' => $r->video_3s === null ? null : (int) $r->video_3s,
            'thruplays' => $r->thruplays === null ? null : (int) $r->thruplays,
        ])->groupBy('kind')->all();
    }

    /** الأيام اللي الحالة أو الميزانية اتغيرت فيها، من الـ snapshot اليومي. */
    private function changes(MetaEntity $e): array
    {
        $out = [];
        $prev = null;
        foreach (DB::table('entity_snapshots')->where('entity_id', $e->id)->orderBy('date')->get() as $s) {
            $now = ['status' => $s->effective_status, 'budget' => $s->daily_budget ?? $s->lifetime_budget];
            if ($prev === null || $prev != $now) {
                $out[] = ['date' => substr($s->date, 0, 10), 'first' => $prev === null, 'from' => $prev, 'to' => $now];
            }
            $prev = $now;
        }

        return array_reverse(array_slice($out, -20));
    }
}
