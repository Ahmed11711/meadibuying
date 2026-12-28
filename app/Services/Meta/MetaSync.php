<?php

namespace App\Services\Meta;

use App\Models\InsightPeriod;
use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/** بيجيب البيانات من Meta ويخزنها. كل دالة خطوة مستقلة وآمن تتكرر. */
class MetaSync
{
    /** من EffectiveStatus في الـ SDK الرسمي. */
    public const STATUSES = [
        'campaign' => ['ACTIVE', 'PAUSED', 'IN_PROCESS', 'WITH_ISSUES'],
        'adset' => ['ACTIVE', 'PAUSED', 'CAMPAIGN_PAUSED', 'IN_PROCESS', 'WITH_ISSUES'],
        'ad' => ['ACTIVE', 'PAUSED', 'CAMPAIGN_PAUSED', 'ADSET_PAUSED', 'IN_PROCESS', 'WITH_ISSUES', 'DISAPPROVED', 'PENDING_REVIEW', 'PENDING_BILLING_INFO', 'PREAPPROVED'],
    ];

    public const EDGES = ['campaign' => 'campaigns', 'adset' => 'adsets', 'ad' => 'ads'];

    public const BREAKDOWNS = [
        'age_gender' => ['age', 'gender'],
        'placement' => ['publisher_platform', 'platform_position'],
        'region' => ['region'],
    ];

    private const ENTITY_FIELDS = [
        'campaign' => 'id,name,effective_status,objective,daily_budget,lifetime_budget,start_time,stop_time,created_time,issues_info',
        'adset' => 'id,name,effective_status,campaign_id,optimization_goal,daily_budget,lifetime_budget,start_time,end_time,created_time,targeting,issues_info',
        'ad' => 'id,name,effective_status,campaign_id,adset_id,created_time,preview_shareable_link,ad_review_feedback,issues_info,creative.thumbnail_width(480).thumbnail_height(480){id,thumbnail_url,image_url,video_id,object_type,title,body,call_to_action_type,effective_object_story_id,instagram_permalink_url}',
    ];

    private MetaClient $client;

    private string $account;

    public function __construct(private readonly IntegrationSetting $settings)
    {
        $this->client = MetaClient::fromSettings($settings);
        $this->account = (string) $settings->meta_account_id;
    }

    public function client(): MetaClient
    {
        return $this->client;
    }

    /** تاريخ النهارده بتوقيت الحساب الإعلاني، لأن Meta بتقسم الأيام بيه. */
    public static function today(IntegrationSetting $s): CarbonImmutable
    {
        return CarbonImmutable::now($s->meta_account['timezone_name'] ?? config('ads.timezone'));
    }

    public function account(): array
    {
        $a = $this->client->get($this->account, ['fields' => 'name,account_id,currency,timezone_name,account_status']);
        $info = [
            'name' => $a['name'] ?? '',
            'currency' => $a['currency'] ?? null,
            'timezone_name' => $a['timezone_name'] ?? null,
            'status' => $a['account_status'] ?? null,
        ];
        if ($this->settings->exists) {
            $this->settings->update(['meta_account' => $info]);
        }

        return $info;
    }

    public function structure(string $level, bool $full): void
    {
        $startedAt = now()->startOfSecond();
        $statuses = [...self::STATUSES[$level], ...($full ? ['ARCHIVED'] : [])];
        $rows = $this->client->paginate("{$this->account}/".self::EDGES[$level], [
            'fields' => self::ENTITY_FIELDS[$level],
            'effective_status' => $statuses,
            'limit' => $level === 'ad' ? 100 : 200,
        ]);

        $today = self::today($this->settings)->toDateString();
        foreach ($this->chunk($rows, 200) as $chunk) {
            $entities = array_map(fn ($r) => $this->entity($level, $r, $startedAt), $chunk);
            MetaEntity::upsert($entities, ['id']);
            DB::table('entity_snapshots')->upsert(array_map(fn ($e) => [
                'entity_id' => $e['id'],
                'date' => $today,
                'effective_status' => $e['effective_status'],
                'daily_budget' => $e['daily_budget'],
                'lifetime_budget' => $e['lifetime_budget'],
            ], $entities), ['entity_id', 'date']);
        }

        // الجلب الكامل بيطلب كل الحالات ما عدا المحذوف، فاللي مرجعش يبقى اتحذف.
        if ($full) {
            MetaEntity::where('account_id', $this->account)->where('level', $level)
                ->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '<', $startedAt))
                ->update(['effective_status' => 'DELETED']);
        }
    }

    public function insights(string $level, string $since, string $until): void
    {
        $fields = [...$this->identityFields($level), ...InsightsParser::FIELDS];
        $rows = $this->insightRows($level, $since, $until, ['fields' => implode(',', $fields), 'time_increment' => 1]);

        foreach ($this->chunk($rows, 300) as $chunk) {
            $this->ensureEntities($level, $chunk);
            DB::table('insights_daily')->upsert(array_map(fn ($r) => [
                'account_id' => $this->account,
                'level' => $level,
                'entity_id' => $r["{$level}_id"],
                'date' => $r['date_start'],
            ] + InsightsParser::daily($r), $chunk), ['entity_id', 'date']);
        }
    }

    public function extras(string $since, string $until): void
    {
        $load = function (bool $video) use ($since, $until) {
            $rows = $this->insightRows('ad', $since, $until, ['fields' => implode(',', ['ad_id', ...ExtrasParser::fields($video)]), 'time_increment' => 1]);
            foreach ($this->chunk($rows, 300) as $chunk) {
                DB::table('ad_extras_daily')->upsert(array_map(fn ($r) => [
                    'account_id' => $this->account, 'ad_id' => $r['ad_id'], 'date' => $r['date_start'],
                ] + ExtrasParser::daily($r, $video), $chunk), ['ad_id', 'date']);
            }
        };
        $this->withFallback(fn () => $load(true), fn () => $load(false));
    }

    /** لو Meta رفضت الحقول الإضافية (إصدار مختلف مثلاً) نكمل بالأساسي بدل ما نخسر الكل. */
    private function withFallback(callable $all, callable $basic): mixed
    {
        try {
            return $all();
        } catch (MetaApiException $e) {
            if ($e->type !== 'invalid') {
                throw $e;
            }

            return $basic();
        }
    }

    public function breakdown(string $kind, string $since, string $until): void
    {
        $dims = self::BREAKDOWNS[$kind];
        $rows = $this->insightRows('ad', $since, $until, [
            'fields' => implode(',', ['ad_id', ...InsightsParser::BREAKDOWN_FIELDS]),
            'breakdowns' => implode(',', $dims),
            'time_increment' => 1,
        ]);

        foreach ($this->chunk($rows, 400) as $chunk) {
            DB::table('insight_breakdowns')->upsert(array_map(fn ($r) => [
                'account_id' => $this->account,
                'ad_id' => $r['ad_id'],
                'date' => $r['date_start'],
                'kind' => $kind,
                'key1' => mb_substr((string) ($r[$dims[0]] ?? 'unknown'), 0, 100),
                'key2' => isset($dims[1]) ? mb_substr((string) ($r[$dims[1]] ?? 'unknown'), 0, 100) : '',
            ] + InsightsParser::counts($r), $chunk), ['ad_id', 'date', 'kind', 'key1', 'key2']);
        }
    }

    /** الوصول والتكرار ومتوسط المشاهدة للفترة كاملة. */
    public function period(InsightPeriod $period): void
    {
        $since = substr((string) $period->since, 0, 10);
        $until = substr((string) $period->until, 0, 10);
        $idField = $period->level === 'account' ? 'account_id' : "{$period->level}_id";
        $load = fn (string $more = '') => iterator_to_array($this->insightRows($period->level, $since, $until, [
            'fields' => "$idField,reach,frequency,video_avg_time_watched_actions$more",
        ], splittable: false), false);
        $rows = $period->level === 'ad' ? $this->withFallback(fn () => $load(',unique_clicks,'.implode(',', ExtrasParser::RANKINGS)), $load) : $load();

        DB::transaction(function () use ($period, $rows, $idField) {
            DB::table('insight_period_rows')->where('insight_period_id', $period->id)->delete();
            foreach (array_chunk($rows, 400) as $chunk) {
                DB::table('insight_period_rows')->insert(array_map(fn ($r) => [
                    'insight_period_id' => $period->id,
                    'entity_id' => $period->level === 'account' ? $this->account : $r[$idField],
                    'reach' => (int) ($r['reach'] ?? 0),
                    'frequency' => (float) ($r['frequency'] ?? 0),
                    'avg_watch' => InsightsParser::video($r, 'video_avg_time_watched_actions'),
                    'unique_clicks' => isset($r['unique_clicks']) ? (int) $r['unique_clicks'] : null,
                ] + array_map(fn ($k) => $r[$k] ?? null, array_combine(ExtrasParser::RANKINGS, ExtrasParser::RANKINGS)), $chunk));
            }
            $period->update(['status' => 'ready', 'error' => null, 'fetched_at' => now()]);
        });
    }

    /** لو الطلب كبير: نقسم الفترة نصين، ولو مش قابلة للقسمة نستخدم تقرير async. */
    private function insightRows(string $level, string $since, string $until, array $params, bool $splittable = true): Generator
    {
        $query = $params + [
            'level' => $level,
            'time_range' => ['since' => $since, 'until' => $until],
            'use_unified_attribution_setting' => true,
            'limit' => 500,
        ];
        if ($level !== 'account') {
            // من غير الفلتر ده Meta بتشيل المؤرشف والمحذوف، فمجموع الصرف بيطلع ناقص.
            $query['filtering'] = [[
                'field' => "$level.effective_status",
                'operator' => 'IN',
                'value' => [...self::STATUSES[$level], 'ARCHIVED', 'DELETED'],
            ]];
        }

        try {
            yield from $this->client->paginate("{$this->account}/insights", $query);

            return;
        } catch (MetaApiException $e) {
            if ($e->type !== 'too_much') {
                throw $e;
            }
        }

        // الصفوف اللي اتجابت قبل الخطأ ممكن تتكرر، والتخزين upsert فمفيش ضرر.
        if ($splittable && $since < $until) {
            $a = CarbonImmutable::parse($since);
            $mid = $a->addDays(intdiv((int) $a->diffInDays(CarbonImmutable::parse($until)), 2));
            yield from $this->insightRows($level, $since, $mid->toDateString(), $params);
            yield from $this->insightRows($level, $mid->addDay()->toDateString(), $until, $params);

            return;
        }

        yield from $this->asyncRows($query);
    }

    private function asyncRows(array $query): Generator
    {
        $id = $this->client->post("{$this->account}/insights", collect($query)->except('limit')->all())['report_run_id'] ?? null;
        if (! $id) {
            throw new MetaApiException('invalid', 'Meta مرجّعتش رقم التقرير.');
        }
        for ($i = 0; $i < 60; $i++) {
            $run = $this->client->get((string) $id, ['fields' => 'async_status,async_percent_completion']);
            $status = $run['async_status'] ?? '';
            if ($status === 'Job Completed' && (int) ($run['async_percent_completion'] ?? 0) === 100) {
                yield from $this->client->paginate("$id/insights", ['limit' => 500]);

                return;
            }
            if (in_array($status, ['Job Failed', 'Job Skipped'], true)) {
                throw new MetaApiException('invalid', "تقرير Meta فشل: $status");
            }
            Sleep::for(min(15, 2 + $i))->seconds();
        }
        throw new MetaApiException('invalid', 'تقرير Meta اتأخر أكتر من المتوقع.');
    }

    private function entity(string $level, array $r, $now): array
    {
        $json = fn ($v) => $v ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $issues = array_merge(
            array_map(fn ($i) => trim(($i['error_summary'] ?? '').': '.($i['error_message'] ?? ''), ': '), $r['issues_info'] ?? []),
            $this->flattenFeedback($r['ad_review_feedback'] ?? []),
        );

        return [
            'id' => $r['id'],
            'account_id' => $this->account,
            'level' => $level,
            'campaign_id' => $level === 'campaign' ? null : ($r['campaign_id'] ?? null),
            'adset_id' => $level === 'ad' ? ($r['adset_id'] ?? null) : null,
            'name' => mb_substr($r['name'] ?? '', 0, 500),
            'effective_status' => $r['effective_status'] ?? null,
            'objective' => $r['objective'] ?? $r['optimization_goal'] ?? null,
            'daily_budget' => $this->money($r['daily_budget'] ?? null),
            'lifetime_budget' => $this->money($r['lifetime_budget'] ?? null),
            'start_time' => $this->time($r['start_time'] ?? null) ?? $this->time($r['created_time'] ?? null),
            'end_time' => $this->time($r['end_time'] ?? null) ?? $this->time($r['stop_time'] ?? null),
            'targeting' => $json($r['targeting'] ?? null),
            'creative' => $json($r['creative'] ?? null),
            'preview_link' => $r['preview_shareable_link'] ?? null,
            'issues' => $json(array_values(array_filter($issues))),
            'synced_at' => $now,
        ];
    }

    /** ad_review_feedback شكله الداخلي مش موثق بالكامل، فبناخد أي نصوص جواه. */
    private function flattenFeedback(array $feedback): array
    {
        $out = [];
        array_walk_recursive($feedback, function ($v, $k) use (&$out) {
            if (is_string($v)) {
                $out[] = is_string($k) ? "$k: $v" : $v;
            }
        });

        return array_values(array_unique($out));
    }

    /** عناصر ظهرت في الأرقام ومش عندنا (غالباً محذوفة): نسجل اسمها على الأقل. */
    private function ensureEntities(string $level, array $rows): void
    {
        $stubs = [];
        foreach ($rows as $r) {
            $stubs[$r["{$level}_id"]] = [
                'id' => $r["{$level}_id"],
                'account_id' => $this->account,
                'level' => $level,
                'campaign_id' => $level === 'campaign' ? null : ($r['campaign_id'] ?? null),
                'adset_id' => $level === 'ad' ? ($r['adset_id'] ?? null) : null,
                'name' => mb_substr($r["{$level}_name"] ?? '', 0, 500),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('meta_entities')->insertOrIgnore(array_values($stubs));
    }

    private function identityFields(string $level): array
    {
        return match ($level) {
            'campaign' => ['campaign_id', 'campaign_name'],
            'adset' => ['campaign_id', 'adset_id', 'adset_name'],
            'ad' => ['campaign_id', 'adset_id', 'ad_id', 'ad_name'],
        };
    }

    private function money(mixed $minor): ?float
    {
        if ($minor === null || (float) $minor == 0.0) {
            return null;
        }
        $zero = in_array($this->settings->meta_account['currency'] ?? 'EGP', config('ads.meta.zero_decimal_currencies'), true);

        return (float) $minor / ($zero ? 1 : 100);
    }

    /** Meta بترجّع 1969/1970 لما التاريخ مش متحدد، وMySQL TIMESTAMP مداه 1970-2038. */
    private function time(?string $v): ?string
    {
        if (! $v) {
            return null;
        }
        $t = CarbonImmutable::parse($v)->utc();

        return $t->year >= 2000 && $t->year <= 2037 ? $t->toDateTimeString() : null;
    }

    private function chunk(iterable $rows, int $size): Generator
    {
        $buf = [];
        foreach ($rows as $r) {
            $buf[] = $r;
            if (count($buf) === $size) {
                yield $buf;
                $buf = [];
            }
        }
        if ($buf) {
            yield $buf;
        }
    }
}
