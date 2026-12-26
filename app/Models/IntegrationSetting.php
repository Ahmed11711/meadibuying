<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationSetting extends Model
{
    protected $guarded = [];

    protected $hidden = ['meta_token', 'google_credentials'];

    protected function casts(): array
    {
        return [
            'meta_token' => 'encrypted',
            'google_credentials' => 'encrypted:array',
            'meta_account' => 'array',
            'sales_tabs' => 'array',
            'sales_columns' => 'array',
            'codes_columns' => 'array',
            'meta_tested_at' => 'datetime',
            'google_tested_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self(['header_row' => 1]);
    }

    public function metaReady(): bool
    {
        return $this->meta_token && $this->meta_account_id;
    }

    public function apiVersion(): string
    {
        return $this->meta_api_version ?: config('ads.meta.default_version');
    }

    /** الشكل الوحيد المسموح يوصل للمتصفح: من غير أي مفتاح كامل. */
    public function forBrowser(): array
    {
        $google = $this->google_credentials;

        return [
            'meta' => [
                'token_last4' => $this->meta_token ? substr($this->meta_token, -4) : null,
                'account_id' => $this->meta_account_id,
                'api_version' => $this->apiVersion(),
                'version_sunset' => config('ads.meta.version_sunsets')[$this->apiVersion()] ?? null,
                'account' => $this->meta_account,
                'tested_at' => $this->meta_tested_at?->toIso8601String(),
            ],
            'google' => [
                'client_email' => $google['client_email'] ?? null,
                'key_last4' => isset($google['private_key_id']) ? substr($google['private_key_id'], -4) : null,
                'sheet_url' => $this->sheet_id ? "https://docs.google.com/spreadsheets/d/{$this->sheet_id}/edit" : null,
                'sales_tabs' => $this->sales_tabs ?? [],
                'codes_tab' => $this->codes_tab,
                'header_row' => $this->header_row ?? 1,
                'sales_columns' => (object) ($this->sales_columns ?? []),
                'codes_columns' => (object) ($this->codes_columns ?? []),
                'tested_at' => $this->google_tested_at?->toIso8601String(),
            ],
        ];
    }
}
