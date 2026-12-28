import { allColumns } from './columns';
import { DASH, dec, int, pct } from './format';

export const RANK = {
    ABOVE_AVERAGE: 'أعلى من المتوسط', AVERAGE: 'متوسط', BELOW_AVERAGE_35: 'أقل من المتوسط (أضعف 35%)', BELOW_AVERAGE_20: 'أقل من المتوسط (أضعف 20%)', BELOW_AVERAGE_10: 'أقل من المتوسط (أضعف 10%)',
};
export const RANKINGS = { quality_ranking: 'ترتيب الجودة', engagement_rate_ranking: 'ترتيب التفاعل', conversion_rate_ranking: 'ترتيب التحويل' };

const m = (key, label, fmt = int, hint, low = false) => ({ key, label, fmt, hint, best: low ? 'low' : 'high' });

/** كل المؤشرات بالمجموعات. sales: من الشيت، فمش بتظهر من غيره. */
export function videoGroups(tz) {
    const base = Object.fromEntries(allColumns(tz).map((c) => [c.key, c]));
    const b = (key, extra = {}) => ({ ...base[key], ...extra });
    return [
        { label: 'المبيعات (من الشيت)', sales: true, items: [
            m('profit', 'الربح', dec, 'المحصل في الشيت − الصرف، من غير أي مصاريف تانية'), b('roas'), b('orders'), b('collected'), b('cost_per_order'), b('close_rate'),
        ] },
        { label: 'المشاهدة', items: [
            m('video_plays', 'مرات التشغيل'), m('video_2s', 'مشاهدات 2 ث', int, 'ثانيتين متواصلين'), b('video_3s'), b('thruplays', { label: 'مشاهدات 15 ث', hint: 'ThruPlay من Meta: اتفرج 15 ثانية، أو كمّل الفيديو لو أقصر من كده' }), m('video_30s', 'مشاهدات 30 ث'),
            b('hook_rate'), b('hold_rate', { hint: 'مشاهدات 15 ثانية ÷ مشاهدات 3 ثواني' }), b('video_p25', { label: 'وصلوا 25%' }), b('video_p50', { label: 'وصلوا 50%' }), b('video_p75', { label: 'وصلوا 75%' }), m('video_p95', 'وصلوا 95%'), b('video_p100', { label: 'وصلوا 100%' }),
            m('complete_rate', 'نسبة الإكمال', pct, 'وصلوا 100% ÷ مشاهدات 3 ثواني'), b('avg_watch'), m('cost_per_3s', 'تكلفة مشاهدة 3 ث', dec, null, true), m('cost_per_15s', 'تكلفة مشاهدة 15 ث', dec, null, true),
        ] },
        { label: 'الصرف والظهور', items: [b('spend'), b('impressions'), b('reach'), b('frequency'), b('cpm'), m('cpp', 'تكلفة 1000 وصول', dec, null, true)] },
        { label: 'النقرات', items: [
            b('link_ctr'), m('ctr_all', 'CTR الكل', pct, 'كل النقرات ÷ الظهور'), m('unique_ctr', 'CTR فريد', pct, 'الناس اللي ضغطت ÷ الوصول'), m('outbound_ctr', 'CTR خارجي', pct), m('clicks', 'كل النقرات'), b('link_clicks'), m('unique_clicks', 'نقرات فريدة'),
            m('outbound_clicks', 'نقرات خارجية', int, 'نقرات بتطلع بره فيسبوك وإنستجرام'), m('cpc_all', 'CPC الكل', dec, null, true), m('cpc_link', 'CPC للرابط', dec, null, true), m('landing_views', 'زيارات الصفحة'), m('cost_per_landing', 'تكلفة زيارة الصفحة', dec, null, true),
        ] },
        { label: 'الرسايل', items: [b('conversations'), b('cost_per_conversation'), b('conv_rate_clicks'), b('conv_rate_impressions'), m('new_contacts', 'جهات مراسلة جديدة'), m('cost_per_contact', 'تكلفة جهة المراسلة', dec, null, true)] },
        { label: 'التفاعل', items: [m('post_engagement', 'التفاعل مع البوست'), m('engagement_rate', 'نسبة التفاعل', pct, 'التفاعل ÷ الظهور'), m('reactions', 'ريأكشنز'), m('comments', 'كومنتات'), m('shares', 'شير'), m('saves', 'حفظ'), m('page_likes', 'لايكات الصفحة')] },
        { label: 'التحويلات (من Meta)', items: [
            m('leads', 'Leads'), m('cost_per_lead', 'تكلفة الـ Lead', dec, null, true), m('content_views', 'مشاهدة محتوى'), m('add_to_cart', 'إضافة للسلة'), m('checkouts', 'بدء الدفع'), m('registrations', 'تسجيلات'),
            b('purchases'), m('cost_per_purchase', 'تكلفة مشتريات Meta', dec, null, true), m('purchase_value', 'قيمة مشتريات Meta', dec), m('meta_roas', 'ROAS من Meta', dec),
        ] },
        { label: 'ترتيب الإعلان', rank: true, items: Object.entries(RANKINGS).map(([key, label]) => ({ key, label, fmt: (v) => RANK[v] ?? DASH, value: (r) => RANK[r[key]] ?? null, hint: 'من Meta، ومحتاج فترة أطول من يوم و500 ظهور على الأقل. لو الفيديو في كذا إعلان، ده ترتيب أعلاهم صرف' })) },
    ];
}

export const OPS = { gte: 'أكبر من أو يساوي', lte: 'أقل من أو يساوي', between: 'بين' };
export const ready = (f) => typeof f.a === 'number' && (f.op !== 'between' || typeof f.b === 'number');
export function passes(f, row) {
    const v = row[f.key];
    if (v == null) return false;
    if (f.op === 'gte') return v >= f.a;
    if (f.op === 'lte') return v <= f.a;
    return v >= Math.min(f.a, f.b) && v <= Math.max(f.a, f.b);
}

export const OBJECTIVES = {
    OUTCOME_ENGAGEMENT: 'التفاعل', OUTCOME_SALES: 'المبيعات', OUTCOME_LEADS: 'العملاء المحتملين', OUTCOME_TRAFFIC: 'الزيارات', OUTCOME_AWARENESS: 'الوعي', OUTCOME_APP_PROMOTION: 'ترويج التطبيق', MESSAGES: 'الرسايل', VIDEO_VIEWS: 'مشاهدات الفيديو', CONVERSIONS: 'التحويلات',
};
export const CTAS = { WHATSAPP_MESSAGE: 'واتساب', MESSAGE_PAGE: 'ابعت رسالة', INSTAGRAM_MESSAGE: 'رسالة إنستجرام', LEARN_MORE: 'اعرف أكتر', SHOP_NOW: 'اشتري دلوقتي', SIGN_UP: 'سجّل', CALL_NOW: 'اتصل' };
