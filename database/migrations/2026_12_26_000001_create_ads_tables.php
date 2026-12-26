<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // صف واحد: إعدادات الربط. الأعمدة السرية مشفرة بـ APP_KEY.
        Schema::create('integration_settings', function (Blueprint $t) {
            $t->id();
            $t->text('meta_token')->nullable();
            $t->string('meta_account_id', 40)->nullable();
            $t->string('meta_api_version', 10)->nullable();
            $t->json('meta_account')->nullable();
            $t->timestamp('meta_tested_at')->nullable();
            $t->longText('google_credentials')->nullable();
            $t->string('sheet_id', 120)->nullable();
            $t->json('sales_tabs')->nullable();
            $t->string('codes_tab')->nullable();
            $t->unsignedSmallInteger('header_row')->default(1);
            $t->json('sales_columns')->nullable();
            $t->json('codes_columns')->nullable();
            $t->timestamp('google_tested_at')->nullable();
            $t->timestamps();
        });

        Schema::create('meta_entities', function (Blueprint $t) {
            $t->string('id', 32)->primary();
            $t->string('account_id', 40);
            $t->string('level', 10);
            $t->string('campaign_id', 32)->nullable()->index();
            $t->string('adset_id', 32)->nullable()->index();
            $t->string('name', 500)->default('');
            $t->string('effective_status', 40)->nullable();
            $t->string('objective', 60)->nullable();
            $t->decimal('daily_budget', 14, 2)->nullable();
            $t->decimal('lifetime_budget', 14, 2)->nullable();
            $t->timestamp('start_time')->nullable();
            $t->timestamp('end_time')->nullable();
            $t->json('targeting')->nullable();
            $t->json('creative')->nullable();
            $t->string('preview_link', 1000)->nullable();
            $t->json('issues')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            $t->index(['account_id', 'level']);
        });

        // حالة وميزانية كل عنصر في كل يوم.
        Schema::create('entity_snapshots', function (Blueprint $t) {
            $t->id();
            $t->string('entity_id', 32);
            $t->date('date');
            $t->string('effective_status', 40)->nullable();
            $t->decimal('daily_budget', 14, 2)->nullable();
            $t->decimal('lifetime_budget', 14, 2)->nullable();
            $t->unique(['entity_id', 'date']);
        });

        $counts = function (Blueprint $t) {
            $t->decimal('spend', 14, 2)->default(0);
            $t->unsignedBigInteger('impressions')->default(0);
            $t->unsignedBigInteger('link_clicks')->default(0);
            $t->unsignedInteger('conversations')->default(0);
            $t->unsignedInteger('purchases')->default(0);
            // null = الإعلان مفيهوش فيديو
            $t->unsignedBigInteger('video_3s')->nullable();
            $t->unsignedBigInteger('thruplays')->nullable();
        };

        Schema::create('insights_daily', function (Blueprint $t) use ($counts) {
            $t->id();
            $t->string('account_id', 40);
            $t->string('level', 10);
            $t->string('entity_id', 32);
            $t->date('date');
            $counts($t);
            $t->unsignedBigInteger('reach')->default(0);
            foreach ([25, 50, 75, 100] as $p) {
                $t->unsignedBigInteger("video_p$p")->nullable();
            }
            $t->decimal('avg_watch', 8, 2)->nullable();
            $t->unique(['entity_id', 'date']);
            $t->index(['account_id', 'level', 'date']);
        });

        Schema::create('insight_breakdowns', function (Blueprint $t) use ($counts) {
            $t->id();
            $t->string('account_id', 40);
            $t->string('ad_id', 32);
            $t->date('date');
            $t->string('kind', 12);
            $t->string('key1', 100)->default('');
            $t->string('key2', 100)->default('');
            $counts($t);
            $t->unique(['ad_id', 'date', 'kind', 'key1', 'key2']);
            $t->index(['account_id', 'kind', 'date']);
        });

        // الوصول والتكرار ومتوسط المشاهدة لا تُجمع من الأيام، فبنجيبها من Meta للفترة كلها.
        Schema::create('insight_periods', function (Blueprint $t) {
            $t->id();
            $t->string('account_id', 40);
            $t->string('level', 10);
            $t->date('since');
            $t->date('until');
            $t->string('status', 10)->default('pending');
            $t->string('error', 500)->nullable();
            $t->timestamp('requested_at')->nullable();
            $t->timestamp('fetched_at')->nullable();
            $t->unique(['account_id', 'level', 'since', 'until']);
        });
        Schema::create('insight_period_rows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('insight_period_id')->constrained()->cascadeOnDelete();
            $t->string('entity_id', 32);
            $t->unsignedBigInteger('reach')->nullable();
            $t->decimal('frequency', 10, 4)->nullable();
            $t->decimal('avg_watch', 8, 2)->nullable();
            $t->unique(['insight_period_id', 'entity_id']);
        });

        Schema::create('sync_runs', function (Blueprint $t) {
            $t->id();
            $t->string('account_id', 40);
            $t->string('kind', 12);
            $t->string('status', 12)->default('queued');
            $t->json('steps');
            $t->unsignedInteger('cursor')->default(0);
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->json('warnings')->nullable();
            $t->string('error', 1000)->nullable();
            $t->timestamp('resume_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['account_id', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['sync_runs', 'insight_period_rows', 'insight_periods', 'insight_breakdowns', 'insights_daily', 'entity_snapshots', 'meta_entities', 'integration_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
