<?php

namespace App\Services\Sales;

use App\Models\IntegrationSetting;
use App\Services\Google\GoogleSheetsException;
use App\Services\Google\SheetsClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class SheetSync
{
    public const REQUIRED = ['date' => 'التاريخ', 'name' => 'اسم العميل', 'phone' => 'رقم التليفون', 'course' => 'الكورس', 'price' => 'السعر', 'payment' => 'حالة الدفع'];

    /** @return array{ok: bool, rows: int, error: ?string}|null null = فيه قراءة شغالة دلوقتي */
    public function run(): ?array
    {
        $lock = Cache::lock('sheet:sync', 300);
        if (! $lock->get()) {
            return null;
        }
        try {
            $result = ['ok' => true, 'rows' => $this->import(IntegrationSetting::current()), 'error' => null];
        } catch (GoogleSheetsException $e) {
            $result = ['ok' => false, 'rows' => 0, 'error' => mb_substr($e->getMessage(), 0, 1000)];
        } finally {
            $lock->release();
        }
        DB::table('sheet_syncs')->insert($result + ['finished_at' => now()]);
        DB::table('sheet_syncs')->where('finished_at', '<', now()->subDays(30))->delete();

        return $result;
    }

    public static function ready(IntegrationSetting $s): bool
    {
        return $s->google_credentials && $s->sheet_id && $s->sales_tabs && $s->sales_columns;
    }

    private function import(IntegrationSetting $s): int
    {
        if (! self::ready($s)) {
            throw new GoogleSheetsException('اربط الشيت واختار التابات والأعمدة من الإعدادات الأول.');
        }
        $client = SheetsClient::fromSettings($s);

        // كل القراءة الأول، والكتابة في الآخر: لو جوجل وقعت، البيانات القديمة بتفضل.
        $sales = [];
        foreach ($s->sales_tabs as $tab) {
            foreach ($this->read($client, $tab, $s->header_row, $s->sales_columns) as $number => $row) {
                $sales[] = $this->sale($tab, $number, $row);
            }
        }
        $sales = self::markDuplicates($sales);

        $codes = [];
        if ($s->codes_tab && ! empty($s->codes_columns['code'])) {
            foreach ($this->read($client, $s->codes_tab, $s->header_row, array_filter($s->codes_columns)) as $row) {
                if ($key = Normalizer::sourceKey($row['code'])) {
                    $codes[] = [
                        'code' => mb_substr(Normalizer::clean($row['code']), 0, 200),
                        'code_key' => $key,
                        'campaign' => mb_substr(Normalizer::clean($row['campaign'] ?? ''), 0, 300) ?: null,
                        'adset' => mb_substr(Normalizer::clean($row['adset'] ?? ''), 0, 300) ?: null,
                    ];
                }
            }
        }

        DB::transaction(function () use ($sales, $codes) {
            foreach (['sales' => $sales, 'sheet_codes' => $codes] as $table => $rows) {
                DB::table($table)->delete();
                foreach (array_chunk($rows, 300) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }
        });

        return count($sales);
    }

    /** @return array<int, array<string, mixed>> رقم الصف في الشيت => القيم. الصفوف الفاضية بتتشال. */
    private function read(SheetsClient $client, string $tab, int $headerRow, array $columns): array
    {
        $rows = $client->rows($tab, $headerRow);
        $headers = array_map(fn ($h) => trim((string) $h), $rows[0] ?? []);
        $index = [];
        foreach ($columns as $field => $header) {
            $i = array_search($header, $headers, true);
            if ($i === false) {
                throw new GoogleSheetsException("العمود \"$header\" مش موجود في تاب \"$tab\". لو اسمه اتغير، عدّل ربط الأعمدة من الإعدادات.");
            }
            $index[$field] = $i;
        }

        $out = [];
        foreach (array_slice($rows, 1) as $n => $cells) {
            $row = array_map(fn ($i) => $cells[$i] ?? '', $index);
            // خانات checkbox بترجع false، ومش بتخلي الصف مليان.
            if (array_filter($row, fn ($v) => ! is_bool($v) && Normalizer::clean($v) !== '')) {
                $out[$headerRow + 1 + $n] = $row;
            }
        }

        return $out;
    }

    private function sale(string $tab, int $number, array $r): array
    {
        $text = fn ($f, $max) => mb_substr(Normalizer::clean($r[$f]), 0, $max) ?: null;
        $phone = Normalizer::phone($r['phone']);
        $values = [
            'date' => Normalizer::date($r['date'], (int) now(config('ads.timezone'))->format('Y')),
            'price' => Normalizer::price($r['price']),
        ];

        $issues = [];
        foreach (self::REQUIRED as $field => $label) {
            if (Normalizer::clean($r[$field]) === '') {
                $issues[] = "$label ناقص";
            } elseif (($field === 'phone' && ! $phone) || (array_key_exists($field, $values) && $values[$field] === null)) {
                $issues[] = "$label مش مفهوم";
            }
        }

        $name = $text('name', 200);
        $rawPhone = $phone ?? $text('phone', 60);

        return $values + [
            'tab' => $tab,
            'row_number' => $number,
            'name' => $name === null ? null : Crypt::encryptString($name),
            'phone' => $rawPhone === null ? null : Crypt::encryptString($rawPhone),
            'phone_key' => $phone ? hash_hmac('sha256', $phone, (string) config('app.key')) : null,
            'course' => $text('course', 200),
            'payment' => $text('payment', 100),
            'payment_type' => Normalizer::payment($r['payment']),
            'source' => $text('source', 200),
            'code_key' => Normalizer::sourceKey($r['source']),
            'moderator' => $text('moderator', 100),
            'issues' => $issues ? json_encode($issues, JSON_UNESCAPED_UNICODE) : null,
            'duplicate_of' => null,
        ];
    }

    /**
     * مكرر = نفس الرقم ونفس الكورس في عمليتين بيع جديدتين، أو نفس تكملة القسط بنفس اليوم والمبلغ.
     * بنعلّم بس، ومش بنشيل حاجة من الحساب.
     */
    public static function markDuplicates(array $sales): array
    {
        $seen = [];
        foreach ($sales as &$s) {
            if (! $s['phone_key']) {
                continue;
            }
            $key = $s['phone_key'].'|'.Normalizer::text($s['course']).'|'.($s['payment_type'] === 'installment_payment' ? "p|{$s['date']}|{$s['price']}" : 'sale');
            isset($seen[$key]) ? $s['duplicate_of'] = $seen[$key] : $seen[$key] = $s['row_number'];
        }

        return $sales;
    }
}
