const nf = (d) => new Intl.NumberFormat('en-US', { minimumFractionDigits: d, maximumFractionDigits: d });
const f0 = nf(0), f1 = nf(1), f2 = nf(2);

export const DASH = '—';
export const int = (v) => (v == null ? DASH : f0.format(v));
export const dec = (v) => (v == null ? DASH : f2.format(v));
export const pct = (v) => (v == null ? DASH : `${f2.format(v)}%`);
export const secs = (v) => (v == null ? DASH : `${f1.format(v)}s`);
export const currency = (code) => (!code || code === 'EGP' ? 'ج.م' : code);

export const date = (iso, tz = 'Africa/Cairo') =>
    iso ? new Intl.DateTimeFormat('ar-EG-u-nu-latn', { day: 'numeric', month: 'short', year: 'numeric', timeZone: tz }).format(new Date(iso)) : DASH;
export const day = (ymd) => new Intl.DateTimeFormat('ar-EG-u-nu-latn', { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${ymd}T00:00:00Z`));
export const time = (iso, tz = 'Africa/Cairo') =>
    iso ? new Intl.DateTimeFormat('ar-EG-u-nu-latn', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', timeZone: tz }).format(new Date(iso)) : DASH;

export const LEVELS = { campaign: 'الحملات', adset: 'المجموعات الإعلانية', ad: 'الإعلانات' };
export const LEVEL_ONE = { campaign: 'حملة', adset: 'مجموعة إعلانية', ad: 'إعلان' };

export const STATUS = {
    ACTIVE: ['شغال', 'good'], PAUSED: ['متوقف', 'off'], CAMPAIGN_PAUSED: ['الحملة متوقفة', 'off'], ADSET_PAUSED: ['المجموعة متوقفة', 'off'],
    IN_PROCESS: ['قيد المعالجة', 'warn'], WITH_ISSUES: ['فيه مشكلة', 'bad'], DISAPPROVED: ['مرفوض', 'bad'], PENDING_REVIEW: ['تحت المراجعة', 'warn'],
    PENDING_BILLING_INFO: ['محتاج بيانات دفع', 'warn'], PREAPPROVED: ['موافقة مبدئية', 'warn'], ARCHIVED: ['مؤرشف', 'off'], DELETED: ['محذوف', 'off'],
};

export function targetingText(t) {
    if (!t) return DASH;
    const g = { male: 'رجال', female: 'ستات', all: 'الكل' }[t.gender];
    return `${t.age_min}-${t.age_max}${t.age_max >= 65 ? '+' : ''}، ${g}، ${t.places.join('، ') || 'من غير مكان محدد'}`;
}

const NAMES = {
    female: 'ستات', male: 'رجال', unknown: 'غير معروف', facebook: 'فيسبوك', instagram: 'إنستجرام', messenger: 'ماسنجر', audience_network: 'Audience Network',
    whatsapp: 'واتساب', threads: 'Threads', feed: 'الفيد', instagram_stories: 'ستوري', facebook_stories: 'ستوري', instagram_reels: 'ريلز', facebook_reels: 'ريلز',
    instagram_explore: 'اكسبلور', instagram_profile_feed: 'فيد البروفايل', marketplace: 'ماركت بليس', search: 'البحث', video_feeds: 'فيد الفيديو', right_hand_column: 'العمود الجانبي',
};
export const keyName = (k) => NAMES[k] ?? k.replaceAll('_', ' ');
