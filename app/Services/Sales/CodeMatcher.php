<?php

namespace App\Services\Sales;

use App\Models\MetaEntity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * كود الشيت ← ad_id. الترتيب: ربط يدوي، ثم اسم الإعلان، ثم تاب الأكواد لو الاسم متكرر.
 * لو لسه أكتر من إعلان محتمل، مش بنختار: بيروح لشاشة الربط اليدوي.
 */
class CodeMatcher
{
    private Collection $ads;

    /** @var array<string, list<string>> */
    private array $byKey = [];

    private array $parents;

    private array $links;

    private array $hints;

    private array $cache = [];

    public function __construct(string $account)
    {
        $this->ads = MetaEntity::where('account_id', $account)->where('level', 'ad')
            ->get(['id', 'name', 'campaign_id', 'adset_id', 'effective_status'])->keyBy('id');
        foreach ($this->ads as $ad) {
            foreach (Normalizer::adKeys($ad->name) as $k) {
                $this->byKey[$k][] = (string) $ad->id;
            }
        }
        $this->parents = MetaEntity::where('account_id', $account)->whereIn('level', ['campaign', 'adset'])->pluck('name', 'id')->all();
        $this->links = DB::table('code_links')->where('account_id', $account)->pluck('ad_id', 'code_key')->all();
        $this->hints = DB::table('sheet_codes')->get()->keyBy('code_key')->all();
    }

    /** @return array{status: string, ad_id: ?string, candidates: list<string>} status: manual|ignored|auto|ambiguous|none */
    public function match(string $key): array
    {
        return $this->cache[$key] ??= $this->resolve($key);
    }

    private function resolve(string $key): array
    {
        if (array_key_exists($key, $this->links)) {
            $id = $this->links[$key];
            if ($id === null) {
                return ['status' => 'ignored', 'ad_id' => null, 'candidates' => []];
            }
            if (isset($this->ads[$id])) {
                return ['status' => 'manual', 'ad_id' => $id, 'candidates' => []];
            }
        }

        $found = $this->byKey[$key] ?? [];
        if (count($found) > 1 && $hint = $this->hints[$key] ?? null) {
            $narrow = array_values(array_filter($found, fn ($id) => $this->same($hint->campaign, $this->ads[$id]->campaign_id)
                && $this->same($hint->adset, $this->ads[$id]->adset_id)));
            if (count($narrow) === 1) {
                $found = $narrow;
            }
        }
        if (count($found) === 1) {
            return ['status' => 'auto', 'ad_id' => $found[0], 'candidates' => []];
        }
        if ($found) {
            return ['status' => 'ambiguous', 'ad_id' => null, 'candidates' => $found];
        }

        // فرق أصفار بس (TA3 / TA03): اقتراح مش ربط.
        $loose = Normalizer::looseKey($key);
        $near = [];
        foreach ($this->byKey as $k => $ids) {
            if (Normalizer::looseKey((string) $k) === $loose) {
                array_push($near, ...$ids);
            }
        }

        return ['status' => 'none', 'ad_id' => null, 'candidates' => array_values(array_unique($near))];
    }

    private function same(?string $hint, ?string $parentId): bool
    {
        return ! $hint || Normalizer::text($hint) === Normalizer::text($this->parents[$parentId] ?? '');
    }

    public function describe(?string $adId): ?array
    {
        $ad = $this->ads[$adId] ?? null;

        return $ad ? [
            'id' => $ad->id, 'name' => $ad->name, 'status' => $ad->effective_status,
            'campaign' => $this->parents[$ad->campaign_id] ?? '', 'adset' => $this->parents[$ad->adset_id] ?? '',
        ] : null;
    }

    public function allAds(): array
    {
        return $this->ads->keys()->map(fn ($id) => $this->describe((string) $id))->sortBy('name')->values()->all();
    }

    /** أوردرات ومحصل لكل عنصر في مستوى معين. @return array<string, array{orders:int, installments:int, collected:float}> */
    public function totals(string $level, string $since, string $until, ?string $course = null): array
    {
        $out = [];
        foreach (SalesReport::byCode($since, $until, $course) as $row) {
            $ad = $this->ads[$this->match($row->code_key)['ad_id']] ?? null;
            $id = $ad ? match ($level) {
                'ad' => $ad->id, 'adset' => $ad->adset_id, 'campaign' => $ad->campaign_id
            } : null;
            if ($id) {
                $out[$id] ??= ['orders' => 0, 'installments' => 0, 'collected' => 0.0];
                $out[$id]['orders'] += (int) $row->orders;
                $out[$id]['installments'] += (int) $row->installments;
                $out[$id]['collected'] += (float) $row->collected;
            }
        }

        return $out;
    }
}
