import { date, dec, int, pct, secs, targetingText } from './format';

const ratio = (a, b, k = 1) => (a == null || !b ? null : (a * k) / b);
const signed = (v) => (v == null ? '—' : v > 0 ? `+${int(v)}` : int(v));
export const DECISION = { scale: ['زوّد', 'text-good'], watch: ['راقب', 'text-warn'], stop: ['وقّف', 'text-bad'], early: ['لسه بدري', 'text-soft'] };
const ORDER = { scale: 4, watch: 3, early: 2, stop: 1 };
export const TAGS = { hook: 'نوع البداية', offer: 'العرض', format: 'الشكل' };

/** sum: بيتجمع. total: بيتحسب من المجاميع. best: الأفضل في المقارنة. */
export const allColumns = (tz) => [
    { key: 'status', label: 'الحالة', value: (r) => r.status },
    { key: 'decision', label: 'القرار المقترح', value: (r) => ORDER[r.decision?.action] ?? null, csv: (r) => (r.decision ? `${DECISION[r.decision.action][0]}: ${r.decision.reason}` : '') },
    { key: 'budget', label: 'الميزانية', value: (r) => r.budget?.amount ?? null },
    { key: 'spend', label: 'الصرف', fmt: dec, sum: true },
    { key: 'conversations', label: 'محادثات بدأت', fmt: int, sum: true, best: 'high' },
    { key: 'cost_per_conversation', label: 'تكلفة المحادثة', fmt: dec, total: (t) => ratio(t.spend, t.conversations), best: 'low' },
    { key: 'orders', label: 'أوردرات الشيت', fmt: int, sum: true, best: 'high', hint: 'بيع كامل أو تقسيط جديد، من غير تكملة الأقساط' },
    { key: 'cost_per_order', label: 'تكلفة البيع', fmt: dec, total: (t) => ratio(t.spend, t.orders), best: 'low' },
    { key: 'collected', label: 'الإيراد', fmt: dec, sum: true, best: 'high', hint: 'كل الفلوس المحصلة في الشيت، ومعاها تكملة الأقساط' },
    { key: 'roas', label: 'ROAS', fmt: dec, total: (t) => ratio(t.collected, t.spend), best: 'high' },
    { key: 'close_rate', label: 'نسبة الإغلاق', fmt: pct, total: (t) => ratio(t.orders, t.conversations, 100), best: 'high', hint: 'الأوردرات ÷ المحادثات' },
    { key: 'not_bought', label: 'كلمونا ولم يشتروا (تقريبي)', fmt: int, total: (t) => (t.conversations ?? 0) - (t.orders ?? 0) },
    { key: 'purchases', label: 'مشتريات Meta', fmt: int, sum: true },
    { key: 'orders_diff', label: 'فرق الشيت عن Meta', fmt: signed, total: (t) => (t.orders ?? 0) - (t.purchases ?? 0), hint: 'أوردرات الشيت − مشتريات Meta' },
    { key: 'conv_rate_impressions', label: 'المحادثات ÷ الظهور', fmt: pct, total: (t) => ratio(t.conversations, t.impressions, 100), best: 'high' },
    { key: 'conv_rate_clicks', label: 'المحادثات ÷ النقرات', fmt: pct, total: (t) => ratio(t.conversations, t.link_clicks, 100), best: 'high' },
    { key: 'hook_rate', label: 'Hook rate', fmt: pct, total: (t) => ratio(t.video_3s, t.video_impressions, 100), best: 'high', hint: 'مشاهدات 3 ثواني ÷ الظهور' },
    { key: 'hold_rate', label: 'Hold rate', fmt: pct, total: (t) => ratio(t.thruplays, t.video_3s, 100), best: 'high', hint: 'ThruPlay ÷ مشاهدات 3 ثواني' },
    { key: 'impressions', label: 'الظهور', fmt: int, sum: true },
    { key: 'reach', label: 'الوصول', fmt: int, meta: true, hint: 'رقم الفترة كلها من Meta، مش مجموع الأيام' },
    { key: 'frequency', label: 'التكرار', fmt: dec, meta: true, best: 'low' },
    { key: 'cpm', label: 'CPM', fmt: dec, total: (t) => ratio(t.spend, t.impressions, 1000), best: 'low' },
    { key: 'link_ctr', label: 'CTR للرابط', fmt: pct, total: (t) => ratio(t.link_clicks, t.impressions, 100), best: 'high' },
    { key: 'link_clicks', label: 'نقرات الرابط', fmt: int, sum: true },
    { key: 'video_3s', label: 'مشاهدات 3 ث', fmt: int, sum: true },
    { key: 'thruplays', label: 'ThruPlay', fmt: int, sum: true },
    { key: 'video_p25', label: '25%', fmt: int, sum: true },
    { key: 'video_p50', label: '50%', fmt: int, sum: true },
    { key: 'video_p75', label: '75%', fmt: int, sum: true },
    { key: 'video_p100', label: '100%', fmt: int, sum: true },
    { key: 'avg_watch', label: 'متوسط المشاهدة', fmt: secs, best: 'high' },
    { key: 'start', label: 'تاريخ البدء', value: (r) => r.start, fmt: (v) => date(v, tz), text: true },
    { key: 'targeting', label: 'الاستهداف', value: (r) => targetingText(r.targeting), levels: ['adset', 'ad'], text: true, wide: true },
    ...Object.entries(TAGS).map(([k, label]) => ({ key: `tag_${k}`, label, value: (r) => r.tags?.[k] ?? null, levels: ['ad'], text: true })),
];

export const value = (c, r) => (c.value ? c.value(r) : r[c.key]);

const base = ['status', 'budget', 'spend'];
export const PRESETS = {
    main: ['الأساسي', ['status', 'decision', 'budget', 'spend', 'conversations', 'cost_per_conversation', 'orders', 'cost_per_order', 'collected', 'roas', 'close_rate', 'purchases', 'orders_diff', 'hook_rate', 'hold_rate', 'frequency', 'start']],
    delivery: ['أداء Meta', [...base, 'impressions', 'reach', 'frequency', 'cpm', 'link_ctr', 'link_clicks', 'conversations', 'cost_per_conversation', 'conv_rate_impressions', 'conv_rate_clicks', 'purchases', 'start', 'targeting']],
    video: ['الفيديو', [...base, 'impressions', 'video_3s', 'hook_rate', 'thruplays', 'hold_rate', 'video_p25', 'video_p50', 'video_p75', 'video_p100', 'avg_watch', 'tag_hook', 'tag_offer', 'tag_format']],
};

export function totalsOf(rows, cols) {
    const t = {};
    for (const c of cols.filter((c) => c.sum)) {
        const v = rows.map((r) => r[c.key]).filter((v) => v != null);
        t[c.key] = v.length ? v.reduce((a, b) => a + b, 0) : null;
    }
    // الصور مش بتدخل في مقام الـ Hook rate
    t.video_impressions = rows.filter((r) => r.video_3s != null).reduce((a, r) => a + r.impressions, 0);
    for (const c of cols.filter((c) => c.total)) t[c.key] = c.total(t);
    return t;
}

export function toCsv(rows, cols) {
    // نص بيبدأ برمز معادلة ممكن Excel ينفذه، فبنسبقه بعلامة اقتباس.
    const cell = (v) => {
        if (typeof v === 'number') return String(Math.round(v * 100) / 100);
        const s = String(v ?? '');
        return `"${(/^[=+\-@\t\r]/.test(s) ? `'${s}` : s).replaceAll('"', '""')}"`;
    };
    const get = (c, r) => (c.csv ? c.csv(r) : c.key === 'start' ? c.fmt(value(c, r)) : value(c, r));
    const lines = [['ID', 'الاسم', ...cols.map((c) => c.label)].map(cell), ...rows.map((r) => [`"${r.id}"`, cell(r.name), ...cols.map((c) => cell(get(c, r)))])];
    return `\uFEFF${lines.map((l) => l.join(',')).join('\r\n')}`;
}
