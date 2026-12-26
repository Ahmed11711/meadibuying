<?php

namespace App\Services\Sales;

use App\Models\Sale;
use App\Support\Prefs;
use Illuminate\Support\Facades\DB;

/** أداء المودريتور والكورس، والأقساط المتبقية. */
class TeamReport
{
    public function build(string $since, string $until): array
    {
        $prices = Prefs::get('course_prices', []);

        return [
            'moderators' => $this->group('moderator', $since, $until),
            'courses' => $this->group('course', $since, $until),
            'course_prices' => $this->coursePrices($prices),
            'remaining' => $this->remaining($prices),
        ];
    }

    /** بيجمع الكتابات المختلفة لنفس الاسم (أ/ا، ة/ه، مسافات). */
    public function group(string $column, string $since, string $until): array
    {
        $rows = DB::table('sales')->whereBetween('date', [$since, $until])->groupBy($column)->selectRaw("$column as name, ".SalesReport::SUMS)->get();
        $total = max(1, $rows->sum('orders'));

        return $rows->groupBy(fn ($r) => Normalizer::text($r->name))->map(fn ($g) => [
            'name' => $g->sortByDesc('total')->first()->name,
            'orders' => (int) $g->sum('orders'),
            'installments' => (int) $g->sum('installments'),
            'completions' => (int) $g->sum('completions'),
            'collected' => (float) $g->sum('collected'),
            'average' => $g->sum('orders') ? $g->sum('collected') / $g->sum('orders') : null,
            'share' => $g->sum('orders') / $total * 100,
        ])->sortByDesc('collected')->values()->all();
    }

    private function coursePrices(array $prices): array
    {
        return DB::table('sales')->whereNotNull('course')->get(['course', 'price', 'payment_type'])
            ->groupBy(fn ($r) => Normalizer::text($r->course))
            ->map(fn ($g, $key) => [
                'key' => $key, 'name' => $g->first()->course, 'price' => $prices[$key] ?? null,
                // اقتراح بس: أكتر سعر متكرر في البيع الكامل
                'suggested' => ($m = $g->where('payment_type', 'full')->whereNotNull('price')->countBy(fn ($r) => (string) (float) $r->price)->sortDesc()->keys()->first()) === null ? null : (float) $m,
                'has_installments' => $g->contains('payment_type', 'installment'),
            ])->sortByDesc('has_installments')->values()->all();
    }

    /** لكل عميل عنده "تقسيط" في كورس: سعر الكورس − كل اللي دفعه فيه. */
    private function remaining(array $prices): array
    {
        $rows = Sale::query()->whereNotNull('phone_key')->whereNotNull('course')->orderBy('date')
            ->whereIn('phone_key', DB::table('sales')->where('payment_type', 'installment')->whereNotNull('phone_key')->select('phone_key'))->get();
        $list = [];
        $unknown = 0;
        foreach ($rows->groupBy(fn ($s) => $s->phone_key.'|'.Normalizer::text($s->course)) as $g) {
            if (! $g->contains('payment_type', 'installment')) {
                continue;
            }
            $price = $prices[Normalizer::text($g[0]->course)] ?? null;
            if (! $price) {
                $unknown++;

                continue;
            }
            $paid = (float) $g->sum('price');
            if ($price - $paid > 0.5) {
                $last = $g->last();
                $list[] = [
                    'name' => $last->name, 'phone' => $last->phone, 'course' => $last->course, 'moderator' => $last->moderator,
                    'paid' => $paid, 'price' => (float) $price, 'remaining' => $price - $paid, 'last' => $last->date ? substr((string) $last->date, 0, 10) : null,
                ];
            }
        }
        usort($list, fn ($a, $b) => $a['last'] <=> $b['last']);

        return ['rows' => $list, 'total' => array_sum(array_column($list, 'remaining')), 'unknown' => $unknown];
    }
}
