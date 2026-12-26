<?php

namespace App\Http\Controllers;

use App\Models\IntegrationSetting;
use App\Services\Google\GoogleSheetsException;
use App\Services\Google\SheetsClient;
use App\Services\Meta\MetaApiException;
use App\Services\Meta\MetaClient;
use App\Services\Meta\MetaSync;
use App\Support\Prefs;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class SettingsController extends Controller
{
    private const MESSAGES = [
        'required' => 'الخانة دي مطلوبة.',
        'meta_account_id.regex' => 'رقم الحساب لازم يكون زي act_1234567890.',
        'meta_api_version.regex' => 'اكتب الإصدار بالشكل ده: v25.0',
        'meta_token.min' => 'التوكن قصير، راجع إنك نسخته كامل.',
        'key_file.max' => 'الملف أكبر من المتوقع.',
        'integer' => 'اكتب رقم صحيح.',
        'between' => 'الرقم لازم يكون بين :min و :max.',
    ];

    public function show()
    {
        return Inertia::render('Settings', ['settings' => IntegrationSetting::current()->forBrowser(), 'rules' => Prefs::rules()]);
    }

    public function saveMeta(Request $request)
    {
        $s = IntegrationSetting::current();
        $account = trim((string) $request->input('meta_account_id'));
        $request->merge(['meta_account_id' => ctype_digit($account) ? "act_$account" : $account]);
        $data = $request->validate([
            'meta_token' => [$s->meta_token ? 'nullable' : 'required', 'string', 'min:20', 'max:2000'],
            'meta_account_id' => ['required', 'regex:/^act_\d{5,25}$/'],
            'meta_api_version' => ['required', 'regex:/^v\d{1,3}\.\d$/'],
        ], self::MESSAGES);

        $data['meta_token'] = trim($data['meta_token'] ?? '') ?: $s->meta_token;
        $s->fill($data);
        if ($s->isDirty('meta_account_id')) {
            $s->meta_account = null;
        }
        $s->meta_tested_at = null;
        $s->save();

        return $this->testMeta();
    }

    public function testMeta()
    {
        $s = IntegrationSetting::current();
        try {
            $client = MetaClient::fromSettings($s);
            $info = (new MetaSync($s))->account();
            // نجرب نفس شكل طلبات المزامنة، عشان أي رفض يبان هنا مش بعدين.
            foreach (['campaign', 'adset', 'ad'] as $level) {
                $client->get("{$s->meta_account_id}/".MetaSync::EDGES[$level], ['fields' => 'id', 'limit' => 1]);
                $client->get("{$s->meta_account_id}/insights", [
                    'level' => $level, 'fields' => 'spend,actions', 'date_preset' => 'last_7d', 'limit' => 1,
                    'filtering' => [['field' => "$level.effective_status", 'operator' => 'IN', 'value' => [...MetaSync::STATUSES[$level], 'ARCHIVED', 'DELETED']]],
                ]);
            }
        } catch (MetaApiException $e) {
            return $this->flash('meta', false, $e->getMessage());
        }
        $s->update(['meta_tested_at' => now()]);

        return $this->flash('meta', true, "الاتصال شغال: {$info['name']}، العملة {$info['currency']}، التوقيت {$info['timezone_name']}.");
    }

    public function deleteMetaToken()
    {
        IntegrationSetting::current()->fill(['meta_token' => null, 'meta_tested_at' => null])->save();

        return $this->flash('meta', true, 'التوكن اتمسح من السيرفر.');
    }

    public function saveGoogle(Request $request)
    {
        $s = IntegrationSetting::current();
        $request->validate([
            'key_file' => [$s->google_credentials ? 'nullable' : 'required', 'file', 'max:64'],
            'sheet_url' => ['required', 'string', 'max:500'],
        ], self::MESSAGES);

        if (! $id = SheetsClient::idFromUrl($request->string('sheet_url')->toString())) {
            throw ValidationException::withMessages(['sheet_url' => 'الرابط ده مش رابط Google Sheet.']);
        }
        if ($request->hasFile('key_file')) {
            try {
                // الملف بيتقري من مكان الرفع المؤقت ومش بيتخزن على الديسك.
                $s->google_credentials = SheetsClient::parseKeyFile($request->file('key_file')->get());
            } catch (GoogleSheetsException $e) {
                throw ValidationException::withMessages(['key_file' => $e->getMessage()]);
            }
        }
        if ($s->sheet_id !== $id) {
            $s->fill(['sheet_id' => $id, 'sales_tabs' => null, 'codes_tab' => null, 'sales_columns' => null, 'codes_columns' => null]);
        }
        $s->google_tested_at = null;
        $s->save();

        return $this->testGoogle();
    }

    public function testGoogle()
    {
        $s = IntegrationSetting::current();
        try {
            $info = SheetsClient::fromSettings($s)->describe();
        } catch (GoogleSheetsException $e) {
            return $this->flash('google', false, $e->getMessage());
        }
        $s->update(['google_tested_at' => now()]);

        return $this->flash('google', true, "الاتصال شغال: \"{$info['title']}\"، فيه ".count($info['tabs']).' تاب.');
    }

    public function deleteGoogleKey()
    {
        IntegrationSetting::current()->fill(['google_credentials' => null, 'google_tested_at' => null])->save();

        return $this->flash('google', true, 'المفتاح اتمسح من السيرفر.');
    }

    /** JSON لواجهة ربط الأعمدة: التابات، أو عناوين تاب معين. */
    public function sheetInfo(Request $request)
    {
        $data = $request->validate(['tab' => 'nullable|string|max:200', 'row' => 'nullable|integer|between:1,50'], self::MESSAGES);
        try {
            $client = SheetsClient::fromSettings(IntegrationSetting::current());

            return response()->json(isset($data['tab'])
                ? ['headers' => $client->headers($data['tab'], (int) ($data['row'] ?? 1))]
                : ['tabs' => $client->describe()['tabs']]);
        } catch (GoogleSheetsException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function saveMapping(Request $request)
    {
        $col = 'required|string|max:200';
        $data = $request->validate([
            'sales_tabs' => 'required|array|min:1', 'sales_tabs.*' => 'string|max:200',
            'codes_tab' => 'nullable|string|max:200',
            'header_row' => 'required|integer|between:1,50',
            'sales_columns.date' => $col, 'sales_columns.name' => $col, 'sales_columns.phone' => $col, 'sales_columns.course' => $col,
            'sales_columns.price' => $col, 'sales_columns.payment' => $col, 'sales_columns.source' => $col, 'sales_columns.moderator' => $col,
            'codes_columns.code' => 'required_with:codes_tab|nullable|string|max:200',
            'codes_columns.campaign' => 'nullable|string|max:200',
            'codes_columns.adset' => 'nullable|string|max:200',
        ], self::MESSAGES + ['required_with' => 'الخانة دي مطلوبة.']);

        $s = IntegrationSetting::current();
        $s->fill([
            'sales_tabs' => array_values($data['sales_tabs']),
            'codes_tab' => $data['codes_tab'] ?? null,
            'header_row' => $data['header_row'],
            'sales_columns' => $data['sales_columns'],
            'codes_columns' => $data['codes_columns'] ?? null,
        ])->save();

        return $this->flash('mapping', true, 'ربط الأعمدة اتحفظ.');
    }

    private function flash(string $section, bool $ok, string $text)
    {
        return redirect('/settings')->with('flash', compact('section', 'ok', 'text'));
    }
}
