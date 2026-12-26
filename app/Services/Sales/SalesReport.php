<?php

namespace App\Services\Sales;

use App\Models\Sale;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SalesReport
{
    private const LIMIT = 300;

    /**
     * أوردر = بيع كامل أو تقسيط جديد. "تكملة قسط" عميل اشترك قبل كده، فبتتجمع في المحصل بس.
     * الصف اللي حالة دفعه فاضية مش بيتعد أوردر، وبيظهر في الصفوف الناقصة.
     */
    public const SUMS = "SUM(CASE WHEN payment_type IN ('full','installment') THEN 1 ELSE 0 END) as orders,
        SUM(CASE WHEN payment_type = 'installment' THEN 1 ELSE 0 END) as installments,
        SUM(CASE WHEN payment_type = 'installment_payment' THEN 1 ELSE 0 END) as completions,
        SUM(CASE WHEN payment_type = 'installment_payment' THEN price ELSE 0 END) as completions_money,
        SUM(CASE WHEN payment_type = 'installment' THEN price ELSE 0 END) as installments_money,
        COALESCE(SUM(price), 0) as collected, COUNT(*) as total";

    public static function byCode(string $since, string $until, ?string $course = null): Collection
    {
        return DB::table('sales')->whereBetween('date', [$since, $until])->whereNotNull('code_key')
            ->when($course, fn ($q) => $q->whereIn('course', self::courses()[$course] ?? ['']))
            ->groupBy('code_key')->selectRaw('code_key, MIN(source) as source, '.self::SUMS)->get();
    }

    /** @return array<string, list<string>> اسم الكورس الموحد => كل الكتابات الموجودة في الشيت */
    public static function courses(): array
    {
        return DB::table('sales')->whereNotNull('course')->distinct()->orderBy('course')->pluck('course')
            ->groupBy(fn ($c) => Normalizer::text($c))->map->all()->all();
    }

    public function build(string $account, string $since, string $until): array
    {
        $matcher = new CodeMatcher($account);
        $t = DB::table('sales')->whereBetween('date', [$since, $until])->selectRaw(self::SUMS)->first();

        $codes = self::byCode($since, $until)->map(function ($r) use ($matcher) {
            $m = $matcher->match($r->code_key);

            return [
                'key' => $r->code_key, 'source' => $r->source, 'status' => $m['status'],
                'ad' => $matcher->describe($m['ad_id']),
                'candidates' => array_values(array_filter(array_map($matcher->describe(...), $m['candidates']))),
                'orders' => (int) $r->orders, 'installments' => (int) $r->installments, 'collected' => (float) $r->collected,
            ];
        })->sortByDesc('orders')->values();

        $range = fn () => Sale::query()->between($since, $until);
        $list = fn ($q) => ['count' => (clone $q)->count(), 'rows' => $q->orderByDesc('date')->orderByDesc('row_number')->limit(self::LIMIT)->get()->map($this->row(...))->all()];

        return [
            'totals' => array_map(fn ($v) => (float) $v, (array) $t),
            'codes' => $codes->all(),
            'needs_link' => $codes->whereIn('status', ['none', 'ambiguous'])->count(),
            'no_code' => $list($range()->whereNull('code_key')),
            // الصف اللي تاريخه ناقص مالوش فترة، فبيظهر دايماً.
            'incomplete' => $list(Sale::query()->whereNotNull('issues')->where(fn ($q) => $q->between($since, $until)->orWhereNull('date'))),
            'duplicates' => $list($range()->whereNotNull('duplicate_of')),
            'payments' => DB::table('sales')->whereNotNull('payment')->groupBy('payment', 'payment_type')->selectRaw('payment, payment_type, COUNT(*) as n')->orderByDesc('n')->limit(30)->get(),
            'ads' => $matcher->allAds(),
        ];
    }

    private function row(Sale $s): array
    {
        return $s->only('id', 'tab', 'row_number', 'name', 'phone', 'course', 'price', 'payment', 'payment_type', 'source', 'moderator', 'issues', 'duplicate_of')
            + ['date' => $s->date ? substr((string) $s->date, 0, 10) : null];
    }
}
