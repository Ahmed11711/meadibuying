<?php

namespace App\Services\Meta;

use App\Models\IntegrationSetting;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use SensitiveParameter;

/**
 * عميل Graph API.
 * - التوكن بيتبعت في الهيدر فقط، فمش بيظهر في أي URL أو رسالة خطأ.
 * - الصفحات بتتجاب بـ cursors.after لأن رابط paging.next بيكون جواه التوكن.
 */
class MetaClient
{
    private const PAUSE_KEY = 'meta:paused_until';

    private int $cooldown = 0;

    public function __construct(
        #[SensitiveParameter] private readonly string $token,
        private readonly string $version,
    ) {}

    public static function fromSettings(IntegrationSetting $s): self
    {
        if (! $s->meta_token) {
            throw new MetaApiException('auth', 'لسه مفيش Access Token محفوظ في الإعدادات.');
        }

        return new self($s->meta_token, $s->apiVersion());
    }

    public function get(string $path, array $params = []): array
    {
        return $this->send('get', $path, $params);
    }

    public function post(string $path, array $params = []): array
    {
        return $this->send('post', $path, $params);
    }

    /** @return Generator<int, array> صف صف، مع تصغير الصفحة لو Meta قالت البيانات كتير. */
    public function paginate(string $path, array $params = []): Generator
    {
        $limit = $params['limit'] ?? config('ads.meta.page_size');
        $after = null;

        while (true) {
            try {
                $page = $this->get($path, array_filter(['limit' => $limit, 'after' => $after] + $params, fn ($v) => $v !== null));
            } catch (MetaApiException $e) {
                if ($e->type === 'too_much' && $limit > 25) {
                    $limit = intdiv($limit, 2);

                    continue;
                }
                throw $e;
            }

            yield from array_values($page['data'] ?? []);

            $next = $page['paging']['cursors']['after'] ?? null;
            if (empty($page['paging']['next']) || ! $next || $next === $after) {
                return;
            }
            $after = $next;
        }
    }

    /** ثواني الانتظار المقترحة قبل الطلب اللي بعده، حسب هيدرز الاستهلاك. */
    public function cooldown(): int
    {
        return $this->cooldown;
    }

    private function send(string $method, string $path, array $params): array
    {
        if (($until = (int) Cache::get(self::PAUSE_KEY)) > time()) {
            throw new MetaApiException('rate', 'Meta طلبت نهدّي الطلبات. هنكمل تلقائياً.', retryAfter: $until - time());
        }

        $params = array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : (is_bool($v) ? ($v ? 'true' : 'false') : $v), $params);
        $url = config('ads.meta.base_url')."/{$this->version}/".ltrim($path, '/');

        for ($attempt = 1; ; $attempt++) {
            try {
                $request = Http::withToken($this->token)->acceptJson()->timeout(config('ads.meta.timeout'))->connectTimeout(15);
                $response = $method === 'post' ? $request->asForm()->post($url, $params) : $request->get($url, $params);
                $this->readUsage($response);
                if ($response->successful() && ! isset($response->json()['error'])) {
                    return $response->json() ?? [];
                }
                $error = $this->toException($response);
            } catch (ConnectionException) {
                $error = new MetaApiException('transient', 'تعذر الاتصال بخوادم Meta. راجع اتصال السيرفر بالإنترنت.');
            }

            if ($error->type === 'rate') {
                Cache::put(self::PAUSE_KEY, time() + $error->retryAfter, $error->retryAfter);
            }
            if ($error->type !== 'transient' || $attempt >= 4) {
                throw $error;
            }
            // backoff تصاعدي مع عشوائية: حوالي 1ث، 2ث، 4ث
            Sleep::for((2 ** ($attempt - 1)) * 1000 + random_int(0, 500))->milliseconds();
        }
    }

    private function toException(Response $r): MetaApiException
    {
        $e = $r->json()['error'] ?? [];
        $code = (int) ($e['code'] ?? 0);
        $sub = (int) ($e['error_subcode'] ?? 0);
        $raw = (string) ($e['error_user_msg'] ?? $e['message'] ?? "HTTP {$r->status()}");
        $detail = ' ('.($code ? "كود $code".($sub ? "/$sub" : '').': ' : '').mb_substr($raw, 0, 300).')';

        // أكواد الـ rate limit من صفحتي Rate Limits وMarketing API Rate Limiting.
        if (in_array($code, [4, 17, 32, 613], true) || ($code >= 80000 && $code <= 80014) || $r->status() === 429) {
            $wait = max(60, min(3600, $this->waitFromHeaders($r) ?: 300));

            return new MetaApiException('rate', 'وصلنا لحد الطلبات المسموح من Meta.'.$detail, $code, $sub, $wait);
        }

        return match (true) {
            $sub === 1487534 => new MetaApiException('too_much', 'البيانات المطلوبة أكبر من المسموح في طلب واحد.'.$detail, $code, $sub),
            // Meta بترجّع كود 1 مع الرسالة دي لما الصفحة تبقى تقيلة.
            $code === 1 && str_contains($raw, 'reduce the amount of data') => new MetaApiException('too_much', 'الصفحة أكبر من المسموح.'.$detail, $code, $sub),
            $code === 190 => new MetaApiException('auth', 'الـ Access Token غير صالح أو انتهت صلاحيته. اعمل توكن جديد وحطه هنا.'.$detail, $code, $sub),
            $code === 2635 => new MetaApiException('version', 'إصدار الـ Graph API ده اتوقف. غيّره لإصدار أحدث.'.$detail, $code, $sub),
            $code === 10, $code === 270, $code >= 200 && $code < 300 => new MetaApiException('permission', 'التوكن مالوش صلاحية على الحساب ده. محتاج ads_read، والمستخدم أو الـ System User لازم يكون مضاف على الحساب الإعلاني.'.$detail, $code, $sub),
            ($e['is_transient'] ?? false) === true, in_array($code, [1, 2], true), $r->serverError() => new MetaApiException('transient', 'خطأ مؤقت من Meta.'.$detail, $code, $sub),
            default => new MetaApiException('invalid', 'Meta رفضت الطلب.'.$detail, $code, $sub),
        };
    }

    private function readUsage(Response $r): void
    {
        $max = 0;
        foreach ($this->usage($r) as $u) {
            $max = max($max, ...array_map(floatval(...), array_values(array_intersect_key($u, array_flip([
                'call_count', 'total_cputime', 'total_time', 'acc_id_util_pct', 'app_id_util_pct',
            ])))) ?: [0]);
        }
        $this->cooldown = $max >= 95 ? max(300, min(3600, $this->waitFromHeaders($r))) : ($max >= 80 ? 60 : 0);
    }

    /** estimated_time_to_regain_access بالدقايق، وreset_time_duration بالثواني. */
    private function waitFromHeaders(Response $r): int
    {
        $wait = 0;
        foreach ($this->usage($r) as $u) {
            $wait = max($wait, (int) ($u['estimated_time_to_regain_access'] ?? 0) * 60);
            if (($u['acc_id_util_pct'] ?? 0) >= 95) {
                $wait = max($wait, (int) ($u['reset_time_duration'] ?? 0));
            }
        }

        return $wait;
    }

    /** @return list<array> */
    private function usage(Response $r): array
    {
        $out = [];
        foreach (['X-App-Usage', 'X-Ad-Account-Usage', 'X-FB-Ads-Insights-Throttle'] as $h) {
            if (is_array($u = json_decode($r->header($h), true))) {
                $out[] = $u;
            }
        }
        // مفتاحه رقم البيزنس، وقيمته قائمة.
        foreach (json_decode($r->header('X-Business-Use-Case-Usage'), true) ?: [] as $list) {
            foreach (is_array($list) ? $list : [] as $u) {
                if (is_array($u)) {
                    $out[] = $u;
                }
            }
        }

        return $out;
    }
}
