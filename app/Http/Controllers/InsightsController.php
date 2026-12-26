<?php

namespace App\Http\Controllers;

use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Services\Dashboard\AdsReport;
use App\Services\Dashboard\Alerts;
use App\Services\Dashboard\Explain;
use App\Services\Dashboard\PeriodReport;
use App\Services\Meta\MetaSync;
use App\Services\Sales\TeamReport;
use App\Support\Prefs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** التنبيهات والمقارنة والأداء، وحفظ الـ Views والـ Tags والملاحظات والقواعد. */
class InsightsController extends Controller
{
    public const TAGS = ['hook', 'offer', 'format'];

    public function alerts()
    {
        return Inertia::render('Alerts', [
            'alerts' => (new Alerts)->build(IntegrationSetting::current()),
            'rules' => Prefs::rules(),
        ]);
    }

    public function compare(Request $request)
    {
        $s = IntegrationSetting::current();
        [$since, $until] = $this->range($request, $s);
        $ids = array_slice(array_filter(explode(',', (string) $request->query('ids', '')), ctype_alnum(...)), 0, 6);

        return Inertia::render('Compare', [
            'filters' => compact('since', 'until') + ['today' => MetaSync::today($s)->toDateString(), 'ids' => $ids],
            'account' => $s->meta_account,
            'formats' => AdsController::PREVIEW_FORMATS,
            'report' => function () use ($s, $since, $until, $ids) {
                $r = (new AdsReport($s))->rows('ad', $since, $until, always: $ids);
                $rows = array_column($r['rows'], null, 'id');

                return ['rows' => array_values(array_filter(array_map(fn ($id) => $rows[$id] ?? null, $ids))), 'period' => $r['period']];
            },
            'tagOptions' => $this->tagOptions(),
        ]);
    }

    /** against: إعلانات بعينها من صفحة المقارنة. من غيرها بيتقارن بكل إعلانات الحساب من نفس النوع. */
    public function explain(Request $request, MetaEntity $entity)
    {
        $this->own($entity, 'ad');
        $s = IntegrationSetting::current();
        [$since, $until] = $this->range($request, $s);
        $against = array_filter(explode(',', (string) $request->query('against', '')), ctype_alnum(...));
        $report = new AdsReport($s);
        $rows = array_column($report->rows('ad', $since, $until, always: [$entity->id])['rows'], null, 'id');
        $ad = $rows[$entity->id];
        $peers = $against
            ? array_intersect_key($rows, array_flip($against))
            : array_filter($rows, fn ($r) => ($r['video_3s'] !== null) === ($ad['video_3s'] !== null));

        return response()->json(Explain::run($ad, array_values($peers), Prefs::rules(), $report->hasSales()) + ['video' => $ad['video_3s'] !== null, 'selected' => (bool) $against]);
    }

    public function reports(Request $request)
    {
        $s = IntegrationSetting::current();
        $today = MetaSync::today($s);
        // الأسبوع في مصر بيبدأ السبت
        $week = $today->subDays(($today->dayOfWeek + 1) % 7);
        $month = $today->startOfMonth();
        if (! $request->hasAny(['since', 'until'])) {
            $request->merge(['since' => $week->toDateString(), 'until' => $today->toDateString()]);
        }
        [$since, $until] = $this->range($request, $s);
        $p = fn ($label, $a, $b) => ['label' => $label, 'since' => $a->toDateString(), 'until' => $b->toDateString()];

        return Inertia::render('Reports', [
            'filters' => compact('since', 'until') + ['today' => $today->toDateString()],
            'account' => $s->meta_account,
            'presets' => [
                $p('الأسبوع ده', $week, $today), $p('الأسبوع اللي فات', $week->subDays(7), $week->subDay()),
                $p('الشهر ده', $month, $today), $p('الشهر اللي فات', $month->subMonth(), $month->subDay()),
            ],
            'report' => fn () => (new PeriodReport)->build($s, $since, $until),
        ]);
    }

    public function team(Request $request)
    {
        $s = IntegrationSetting::current();
        [$since, $until] = $this->range($request, $s);

        return Inertia::render('Team', [
            'filters' => compact('since', 'until') + ['today' => MetaSync::today($s)->toDateString()],
            'report' => (new TeamReport)->build($since, $until),
        ]);
    }

    public function savePrices(Request $request)
    {
        $data = $request->validate(['prices' => 'present|array|max:200', 'prices.*' => 'nullable|numeric|between:0,10000000'], ['numeric' => 'اكتب رقم.', 'between' => 'الرقم مش منطقي.']);
        Prefs::put('course_prices', array_map(floatval(...), array_filter($data['prices'])));

        return $this->ok('أسعار الكورسات اتحفظت.');
    }

    public function saveRules(Request $request)
    {
        $data = $request->validate([
            'target_cpa' => 'nullable|numeric|gt:0|max:10000000',
            'min_spend' => 'nullable|numeric|min:0|max:10000000',
            'scale_pct' => 'required|numeric|between:1,100',
            'stop_pct' => 'required|numeric|between:101,1000',
            'min_orders' => 'required|integer|between:1,1000',
            'max_frequency' => 'required|numeric|between:1,100',
            'cpa_rise_pct' => 'required|numeric|between:1,1000',
        ], ['required' => 'الخانة دي مطلوبة.', 'numeric' => 'اكتب رقم.', 'integer' => 'اكتب رقم صحيح.', 'between' => 'الرقم لازم يكون بين :min و :max.', 'gt' => 'لازم يكون أكبر من صفر.', 'min' => 'لازم يكون صفر أو أكتر.', 'max' => 'الرقم كبير زيادة.']);
        Prefs::put('rules', array_map(fn ($v) => $v === null ? null : (float) $v, $data));

        return redirect('/settings')->with('flash', ['section' => 'rules', 'ok' => true, 'text' => 'القواعد اتحفظت.']);
    }

    public function saveView(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:60',
            'config' => 'required|array:columns,sort,status',
            'config.columns' => 'required|array|min:1|max:60',
            'config.columns.*' => 'string|max:40',
            'config.sort.key' => 'required|string|max:40',
            'config.sort.dir' => 'required|in:1,-1',
            'config.status' => 'nullable|string|max:40',
        ], ['required' => 'اكتب اسم للـ View.']);
        DB::table('saved_views')->upsert([[
            'user_id' => $request->user()->id, 'name' => trim($data['name']), 'config' => json_encode($data['config']), 'created_at' => now(), 'updated_at' => now(),
        ]], ['user_id', 'name'], ['config', 'updated_at']);

        return $this->ok('الـ View اتحفظ.');
    }

    public function deleteView(Request $request, int $id)
    {
        DB::table('saved_views')->where('id', $id)->where('user_id', $request->user()->id)->delete();

        return $this->ok('الـ View اتمسح.');
    }

    public function saveTags(Request $request, MetaEntity $entity)
    {
        $this->own($entity, 'ad');
        $data = $request->validate(['tags' => 'required|array:hook,offer,format', 'tags.*' => 'nullable|string|max:60']);
        foreach ($data['tags'] as $kind => $value) {
            $where = ['ad_id' => $entity->id, 'kind' => $kind];
            trim((string) $value) === '' ? DB::table('ad_tags')->where($where)->delete() : DB::table('ad_tags')->updateOrInsert($where, ['value' => trim($value)]);
        }

        return $this->ok('الـ Tags اتحفظت.');
    }

    public function addNote(Request $request, MetaEntity $entity)
    {
        $this->own($entity);
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'body' => 'required|string|max:1000'], ['required' => 'الخانة دي مطلوبة.', 'max' => 'الملاحظة طويلة.']);
        DB::table('ad_notes')->insert($data + ['entity_id' => $entity->id, 'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return $this->ok('الملاحظة اتسجلت.');
    }

    public function deleteNote(Request $request, int $id)
    {
        DB::table('ad_notes')->where('id', $id)->where('user_id', $request->user()->id)->delete();

        return $this->ok('الملاحظة اتمسحت.');
    }

    public static function tagOptions(): array
    {
        $all = DB::table('ad_tags')->select('kind', 'value')->distinct()->orderBy('value')->get()->groupBy('kind');

        return collect(self::TAGS)->mapWithKeys(fn ($k) => [$k => ($all[$k] ?? collect())->pluck('value')->all()])->all();
    }

    private function own(MetaEntity $e, ?string $level = null): void
    {
        abort_unless($e->account_id === IntegrationSetting::current()->meta_account_id && (! $level || $e->level === $level), 404);
    }

    private function ok(string $text)
    {
        return back()->with('flash', ['ok' => true, 'text' => $text]);
    }
}
