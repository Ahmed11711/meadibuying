<?php

namespace App\Services\Google;

use App\Models\IntegrationSetting;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;
use Throwable;

/** قراءة فقط: الصلاحية المطلوبة spreadsheets.readonly، ومفيش أي دالة كتابة. */
class SheetsClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/spreadsheets.readonly';

    private const BASE = 'https://sheets.googleapis.com/v4/spreadsheets/';

    private ?string $token = null;

    public function __construct(#[SensitiveParameter] private readonly array $credentials, private readonly string $sheetId) {}

    public static function fromSettings(IntegrationSetting $s): self
    {
        if (! $s->google_credentials) {
            throw new GoogleSheetsException('ارفع ملف Service Account (JSON) الأول.');
        }
        if (! $s->sheet_id) {
            throw new GoogleSheetsException('حط رابط الشيت واحفظه الأول.');
        }

        return new self($s->google_credentials, $s->sheet_id);
    }

    public static function idFromUrl(string $url): ?string
    {
        return preg_match('~docs\.google\.com/spreadsheets/(?:u/\d+/)?d/([A-Za-z0-9_-]{20,})~', $url, $m) ? $m[1] : null;
    }

    /** بياخد الحقول المطلوبة بس. token_uri بيتثبت على جوجل عشان الملف ميوجهناش لعنوان تاني. */
    public static function parseKeyFile(#[SensitiveParameter] string $json): array
    {
        $k = json_decode($json, true);
        if (! is_array($k) || ($k['type'] ?? null) !== 'service_account') {
            throw new GoogleSheetsException('الملف ده مش مفتاح Service Account. نزّله من Google Cloud ← Service Accounts ← Keys ← JSON.');
        }
        if (! filter_var($k['client_email'] ?? '', FILTER_VALIDATE_EMAIL) || ! is_string($k['private_key'] ?? null) || ! @openssl_pkey_get_private($k['private_key'])) {
            throw new GoogleSheetsException('ملف المفتاح ناقص أو تالف. نزّل مفتاح جديد.');
        }

        return [
            'type' => 'service_account',
            'client_email' => $k['client_email'],
            'private_key' => $k['private_key'],
            'private_key_id' => (string) ($k['private_key_id'] ?? ''),
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];
    }

    /** @return array{title: string, tabs: list<string>} */
    public function describe(): array
    {
        $r = $this->get('', ['fields' => 'properties.title,sheets.properties(title,sheetType)']);

        return [
            'title' => $r['properties']['title'] ?? '',
            'tabs' => collect($r['sheets'] ?? [])->pluck('properties')
                ->filter(fn ($p) => ($p['sheetType'] ?? 'GRID') === 'GRID')->pluck('title')->values()->all(),
        ];
    }

    /** أسماء الأعمدة في صف العناوين. الخانات الفاضية بتتشال. */
    public function headers(string $tab, int $row): array
    {
        $range = "'".str_replace("'", "''", $tab)."'!{$row}:{$row}";
        $r = $this->get('/values/'.rawurlencode($range));

        return array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $r['values'][0] ?? []), fn ($v) => $v !== '')));
    }

    /** كل صفوف التاب من صف العناوين لتحت. التواريخ serial والأرقام من غير تنسيق. */
    public function rows(string $tab, int $fromRow): array
    {
        $range = "'".str_replace("'", "''", $tab)."'!A{$fromRow}:ZZ";

        return $this->get('/values/'.rawurlencode($range), [
            'valueRenderOption' => 'UNFORMATTED_VALUE',
            'dateTimeRenderOption' => 'SERIAL_NUMBER',
        ])['values'] ?? [];
    }

    private function get(string $path, array $query = []): array
    {
        try {
            $r = Http::withToken($this->token())->acceptJson()->timeout(30)
                ->retry(3, 1000, fn ($e) => $e instanceof ConnectionException || in_array($e->response?->status(), [429, 500, 503], true), throw: false)
                ->get(self::BASE.$this->sheetId.$path, $query);
        } catch (ConnectionException) {
            throw new GoogleSheetsException('تعذر الاتصال بجوجل. راجع اتصال السيرفر بالإنترنت.');
        }
        if ($r->failed()) {
            throw new GoogleSheetsException($this->explain($r));
        }

        return $r->json() ?? [];
    }

    private function token(): string
    {
        if ($this->token) {
            return $this->token;
        }
        try {
            $auth = (new ServiceAccountCredentials(self::SCOPE, $this->credentials))->fetchAuthToken(
                fn (RequestInterface $q) => Http::withHeaders($q->getHeaders())->timeout(30)
                    ->withBody((string) $q->getBody(), $q->getHeaderLine('Content-Type') ?: 'application/x-www-form-urlencoded')
                    ->send($q->getMethod(), (string) $q->getUri())->throw()->toPsrResponse()
            );
        } catch (ConnectionException) {
            throw new GoogleSheetsException('تعذر الاتصال بجوجل. راجع اتصال السيرفر بالإنترنت.');
        } catch (Throwable) {
            throw new GoogleSheetsException('جوجل رفضت المفتاح. غالباً اتلغى أو اتحذف، أو ساعة السيرفر مش مظبوطة. اعمل مفتاح جديد وارفعه.');
        }

        return $this->token = $auth['access_token'] ?? throw new GoogleSheetsException('جوجل مرجّعتش توكن دخول.');
    }

    private function explain(Response $r): string
    {
        $e = $r->json()['error'] ?? [];
        $msg = mb_substr((string) ($e['message'] ?? ''), 0, 300);
        $reasons = array_column($e['details'] ?? [], 'reason');

        return match (true) {
            in_array('SERVICE_DISABLED', $reasons, true) => 'Google Sheets API مش متفعلة في مشروع Google Cloud. فعّلها من APIs & Services وجرب بعد دقيقتين.',
            $r->status() === 403 => "الشيت مش متشارك مع الإيميل ده. شاركه كـ Viewer مع: {$this->credentials['client_email']}",
            $r->status() === 404 => 'الشيت مش موجود. راجع الرابط.',
            $r->status() === 400 && str_contains($msg, 'not supported for this document') => 'الملف ده Excel مرفوع على Drive مش Google Sheet. افتحه واختار File ← Save as Google Sheets واستخدم الرابط الجديد.',
            $r->status() === 400 => "التاب أو صف العناوين مش موجود. ($msg)",
            default => "خطأ من جوجل {$r->status()}: $msg",
        };
    }
}
