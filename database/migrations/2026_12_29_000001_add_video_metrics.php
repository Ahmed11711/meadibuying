<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RANKINGS = ['quality_ranking', 'engagement_rate_ranking', 'conversion_rate_ranking'];

    public function up(): void
    {
        // باقي مؤشرات Ads Manager لكل إعلان في اليوم. null = Meta مرجعتش المؤشر، مش صفر.
        Schema::create('ad_extras_daily', function (Blueprint $t) {
            $t->id();
            $t->string('account_id', 40);
            $t->string('ad_id', 32);
            $t->date('date');
            foreach ([
                'clicks', 'outbound_clicks', 'post_engagement', 'purchase_value', 'video_plays', 'video_2s', 'video_30s', 'video_p95',
                'reactions', 'comments', 'shares', 'saves', 'page_likes', 'landing_views', 'new_contacts',
                'leads', 'content_views', 'add_to_cart', 'checkouts', 'registrations',
            ] as $c) {
                $c === 'purchase_value' ? $t->decimal($c, 14, 2)->nullable() : $t->unsignedBigInteger($c)->nullable();
            }
            $t->unique(['ad_id', 'date']);
            $t->index(['account_id', 'date']);
        });
        Schema::table('insight_period_rows', function (Blueprint $t) {
            $t->unsignedBigInteger('unique_clicks')->nullable();
            foreach (self::RANKINGS as $c) {
                $t->string($c, 30)->nullable();
            }
        });
        // الفترات المحفوظة قديمة ومفيهاش الترتيب، فتتجاب تاني أول ما تتفتح.
        DB::table('insight_periods')->where('level', 'ad')->update(['fetched_at' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_extras_daily');
        Schema::table('insight_period_rows', fn (Blueprint $t) => $t->dropColumn(['unique_clicks', ...self::RANKINGS]));
    }
};
