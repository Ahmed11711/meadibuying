<?php

namespace App\Http\Controllers;

use App\Models\IntegrationSetting;
use App\Models\MetaEntity;
use App\Services\Meta\MetaSync;
use App\Services\Sales\SalesReport;
use App\Services\Sales\SheetSync;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class SalesController extends Controller
{
    public function index(Request $request)
    {
        $s = IntegrationSetting::current();
        [$since, $until] = $this->range($request, $s);

        return Inertia::render('Sales', [
            'filters' => compact('since', 'until') + ['today' => MetaSync::today($s)->toDateString()],
            'ready' => SheetSync::ready($s),
            'report' => fn () => (new SalesReport)->build((string) $s->meta_account_id, $since, $until),
            'sync' => fn () => self::syncState(),
        ]);
    }

    public static function syncState(): array
    {
        $last = DB::table('sheet_syncs')->latest('id')->first();
        $ok = DB::table('sheet_syncs')->where('ok', true)->latest('id')->first();

        return [
            'last_success' => $ok ? str_replace(' ', 'T', $ok->finished_at).'Z' : null,
            'error' => $last && ! $last->ok ? $last->error : null,
        ];
    }

    /** بيقرا الشيت فوراً، من غير انتظار الـ queue. */
    public function refresh(SheetSync $sync)
    {
        $r = $sync->run();

        return back()->with('flash', match (true) {
            $r === null => ['ok' => true, 'text' => 'فيه تحديث شغال دلوقتي، استنى ثواني.'],
            $r['ok'] => ['ok' => true, 'text' => "الشيت اتحدث: {$r['rows']} صف."],
            default => ['ok' => false, 'text' => $r['error']],
        });
    }

    public function link(Request $request)
    {
        $data = $request->validate([
            'key' => 'required|string|max:100',
            'action' => 'required|in:link,ignore,clear',
            'ad_id' => 'required_if:action,link|nullable|string|max:32',
        ]);
        $where = ['account_id' => (string) IntegrationSetting::current()->meta_account_id, 'code_key' => $data['key']];
        if ($data['action'] === 'clear') {
            DB::table('code_links')->where($where)->delete();
        } else {
            $ad = $data['action'] === 'link' ? $data['ad_id'] : null;
            abort_if($ad && ! MetaEntity::whereKey($ad)->where('level', 'ad')->where('account_id', $where['account_id'])->exists(), 422);
            DB::table('code_links')->updateOrInsert($where, ['ad_id' => $ad, 'updated_at' => now(), 'created_at' => now()]);
        }

        return back()->with('flash', ['ok' => true, 'text' => 'الربط اتحفظ.']);
    }
}
