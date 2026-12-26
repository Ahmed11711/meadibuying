<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import DateRange from '../Components/DateRange.vue';
import DayBars from '../Components/DayBars.vue';
import Notice from '../Components/Notice.vue';
import StatusBadge from '../Components/StatusBadge.vue';
import Thumb from '../Components/Thumb.vue';
import { DASH, LEVEL_ONE, STATUS, currency, date, day, dec, int, keyName, pct, secs, targetingText } from '../format';

const props = defineProps({ filters: Object, account: Object, data: Object, formats: Array });
const tz = usePage().props.timezone;
const e = computed(() => props.data.entity);
const cur = computed(() => currency(props.account?.currency));
const range = computed(() => `since=${props.filters.since}&until=${props.filters.until}`);
const change = (r) => router.get(`/items/${e.value.id}`, r, { preserveState: true, preserveScroll: true });

let timer;
onMounted(() => (timer = setInterval(() => props.data.period.pending && !document.hidden && router.reload({ only: ['data'] }), 5000)));
onBeforeUnmount(() => clearInterval(timer));

const stats = computed(() => [
    ['الصرف', dec(e.value.spend)], ['محادثات بدأت', int(e.value.conversations)], ['مشتريات Meta', int(e.value.purchases)], ['الظهور', int(e.value.impressions)],
    ['الوصول', int(e.value.reach)], ['التكرار', dec(e.value.frequency)], ['CPM', dec(e.value.cpm)], ['CTR للرابط', pct(e.value.link_ctr)], ['نقرات الرابط', int(e.value.link_clicks)],
]);
const video = computed(() => [
    ['3 ثواني', int(e.value.video_3s)], ['25%', int(e.value.video_p25)], ['50%', int(e.value.video_p50)], ['75%', int(e.value.video_p75)], ['100%', int(e.value.video_p100)],
    ['ThruPlay', int(e.value.thruplays)], ['متوسط المشاهدة', secs(e.value.avg_watch)],
]);

const kind = ref('age_gender');
const kinds = { age_gender: ['العمر والنوع', 'العمر', 'النوع'], placement: ['المنصة والمكان', 'المنصة', 'مكان الظهور'], region: ['المحافظة', 'المحافظة', null] };
const parts = computed(() => props.data.breakdowns[kind.value] ?? []);
const maxSpend = computed(() => Math.max(...parts.value.map((p) => p.spend), 0) || 1);

const FORMAT = { MOBILE_FEED_STANDARD: 'فيد فيسبوك', FACEBOOK_REELS_MOBILE: 'ريلز فيسبوك', FACEBOOK_STORY_MOBILE: 'ستوري فيسبوك', INSTAGRAM_STANDARD: 'فيد إنستجرام', INSTAGRAM_STORY: 'ستوري إنستجرام', INSTAGRAM_REELS: 'ريلز إنستجرام' };
const format = ref(props.formats[0]), preview = ref(null), loading = ref(false);
const loadPreview = async () => {
    loading.value = true; preview.value = null;
    try {
        const r = await fetch(`/items/${e.value.id}/preview?format=${format.value}`, { headers: { Accept: 'application/json' } });
        const j = await r.json();
        preview.value = r.ok ? j : { error: j.message || 'المعاينة محملتش.' };
    } catch { preview.value = { error: 'المعاينة محملتش. راجع الاتصال وجرب تاني.' }; }
    loading.value = false;
};
const state = (s) => [STATUS[s.status]?.[0] ?? s.status ?? DASH, s.budget ? `ميزانية ${dec(+s.budget)}` : null].filter(Boolean).join('، ');
</script>

<template>
    <Head :title="e.name" />
    <div class="space-y-4">
        <nav class="flex flex-wrap gap-2" aria-label="المسار">
            <Link :href="`/?${range}`" class="text-brand font-semibold hover:underline">كل الحملات</Link>
            <template v-if="e.campaign"><span class="text-soft">/</span><Link :href="`/?level=adset&campaign=${e.campaign.id}&${range}`" class="text-brand font-semibold hover:underline">{{ e.campaign.name }}</Link></template>
            <template v-if="e.adset"><span class="text-soft">/</span><Link :href="`/?level=ad&campaign=${e.campaign?.id ?? ''}&adset=${e.adset.id}&${range}`" class="text-brand font-semibold hover:underline">{{ e.adset.name }}</Link></template>
        </nav>

        <div class="flex flex-wrap items-center gap-3">
            <div class="me-auto min-w-0">
                <h1 class="text-xl font-bold break-words">{{ e.name || e.id }}</h1>
                <p class="flex flex-wrap gap-x-3 text-soft"><span>{{ LEVEL_ONE[e.level] }}</span><StatusBadge :status="e.status" /><span>بدأ {{ date(e.start, tz) }}</span></p>
            </div>
            <DateRange v-bind="{ since: filters.since, until: filters.until, today: filters.today }" @change="change" />
        </div>

        <Notice v-for="i in e.issues" :key="i" kind="bad">{{ i }}</Notice>

        <dl class="card grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-9 gap-px bg-line overflow-hidden">
            <div v-for="[l, v] in stats" :key="l" class="bg-card px-4 py-3"><dt class="text-soft">{{ l }}</dt><dd class="text-lg font-bold num text-end">{{ v }}</dd></div>
        </dl>

        <div class="grid gap-4 lg:grid-cols-[1fr_22rem] items-start">
            <div class="space-y-4 min-w-0">
                <section class="card p-4">
                    <div v-if="data.daily.length" class="grid md:grid-cols-2 gap-6">
                        <DayBars title="الصرف كل يوم" :unit="cur" :points="data.daily.map((d) => ({ date: d.date, value: d.spend }))" :format="dec" />
                        <DayBars title="المحادثات كل يوم" :points="data.daily.map((d) => ({ date: d.date, value: d.conversations }))" :format="int" />
                    </div>
                    <p v-else class="text-soft">مفيش صرف في الفترة دي.</p>
                    <details v-if="data.daily.length" class="mt-4">
                        <summary class="font-semibold text-brand">الأرقام في جدول</summary>
                        <table class="w-full mt-2"><thead><tr><th class="c">اليوم</th><th class="c">الصرف</th><th class="c">المحادثات</th><th class="c">الظهور</th></tr></thead>
                            <tbody><tr v-for="d in data.daily" :key="d.date"><td class="c">{{ day(d.date) }}</td><td class="c"><span class="num">{{ dec(d.spend) }}</span></td><td class="c"><span class="num">{{ int(d.conversations) }}</span></td><td class="c"><span class="num">{{ int(d.impressions) }}</span></td></tr></tbody></table>
                    </details>
                </section>

                <section class="card p-4">
                    <h2 class="font-bold text-base mb-3">الفيديو</h2>
                    <dl v-if="e.video_3s != null" class="grid grid-cols-3 sm:grid-cols-7 gap-3">
                        <div v-for="[l, v] in video" :key="l"><dt class="text-soft">{{ l }}</dt><dd class="font-bold num text-end">{{ v }}</dd></div>
                    </dl>
                    <p v-else class="text-soft">مفيش مشاهدات فيديو في الفترة دي.</p>
                </section>

                <section class="card">
                    <div class="flex flex-wrap gap-2 p-3 border-b border-line">
                        <h2 class="font-bold text-base self-center me-2">التقسيمات</h2>
                        <button v-for="(k, id) in kinds" :key="id" class="btn" :class="kind === id && '!bg-tint !border-brand text-brand-deep'" :aria-pressed="kind === id" @click="kind = id">{{ k[0] }}</button>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead><tr class="bg-page"><th class="c">{{ kinds[kind][1] }}</th><th v-if="kinds[kind][2]" class="c">{{ kinds[kind][2] }}</th><th class="c w-1/4 min-w-36">الصرف ({{ cur }})</th><th class="c">الظهور</th><th class="c">نقرات الرابط</th><th class="c">CTR</th><th class="c">محادثات</th><th class="c">مشاهدات 3 ث</th><th class="c">ThruPlay</th></tr></thead>
                            <tbody>
                                <tr v-for="p in parts" :key="p.key1 + p.key2">
                                    <td class="c">{{ keyName(p.key1) }}</td><td v-if="kinds[kind][2]" class="c">{{ keyName(p.key2) }}</td>
                                    <td class="c"><span class="num">{{ dec(p.spend) }}</span><span class="block h-1.5 mt-1 rounded-e bg-brand" :style="{ width: `${(p.spend / maxSpend) * 100}%` }"></span></td>
                                    <td class="c"><span class="num">{{ int(p.impressions) }}</span></td><td class="c"><span class="num">{{ int(p.link_clicks) }}</span></td>
                                    <td class="c"><span class="num">{{ pct(p.impressions ? (p.link_clicks / p.impressions) * 100 : null) }}</span></td>
                                    <td class="c"><span class="num">{{ int(p.conversations) }}</span></td><td class="c"><span class="num">{{ int(p.video_3s) }}</span></td><td class="c"><span class="num">{{ int(p.thruplays) }}</span></td>
                                </tr>
                                <tr v-if="!parts.length"><td class="c text-soft" colspan="9">مفيش بيانات للتقسيم ده في الفترة دي.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <aside class="space-y-4">
                <section v-if="e.level === 'ad'" class="card p-4 space-y-3">
                    <h2 class="font-bold text-base">الكريتيف</h2>
                    <iframe v-if="preview?.src" :src="preview.src" title="معاينة الإعلان" class="w-full h-[560px] border border-line rounded" sandbox="allow-scripts allow-same-origin allow-popups" referrerpolicy="no-referrer"></iframe>
                    <Thumb v-else :src="e.thumb" :video="e.is_video" class="w-full aspect-square" />
                    <Notice v-if="preview?.error" kind="bad">{{ preview.error }}</Notice>
                    <div class="flex gap-2">
                        <select v-model="format" class="field !h-9" aria-label="شكل المعاينة"><option v-for="f in formats" :key="f" :value="f">{{ FORMAT[f] }}</option></select>
                        <button class="btn" :disabled="loading" @click="loadPreview">{{ loading ? 'بتحمّل…' : 'اعرض المعاينة' }}</button>
                    </div>
                    <a v-if="e.preview_link" :href="e.preview_link" target="_blank" rel="noopener noreferrer" class="text-brand font-semibold hover:underline">افتح المعاينة على فيسبوك</a>
                </section>

                <section class="card p-4 space-y-2">
                    <h2 class="font-bold text-base">الميزانية والاستهداف</h2>
                    <p>الميزانية: <template v-if="e.budget"><b class="num">{{ dec(e.budget.amount) }}</b> {{ cur }} {{ e.budget.type === 'daily' ? 'يومي' : 'إجمالي' }}<template v-if="e.budget.from">، على {{ e.budget.from === 'campaign' ? 'الحملة' : 'المجموعة' }}</template></template><template v-else>{{ DASH }}</template></p>
                    <template v-if="e.targeting">
                        <p>{{ targetingText(e.targeting) }}</p>
                        <p v-if="e.targeting.excluded.length">مستبعد: {{ e.targeting.excluded.join('، ') }}</p>
                        <p v-if="e.targeting.advantage" class="text-soft">Advantage+ شغال، فالسن والنوع اقتراح لـ Meta مش حد ثابت.</p>
                    </template>
                </section>

                <section class="card p-4">
                    <h2 class="font-bold text-base mb-2">تغييرات الحالة والميزانية</h2>
                    <ul class="space-y-2">
                        <li v-for="c in data.changes" :key="c.date"><span class="text-soft">{{ day(c.date) }}:</span> <template v-if="c.first">أول تسجيل: {{ state(c.to) }}</template><template v-else>{{ state(c.from) }} ← {{ state(c.to) }}</template></li>
                        <li v-if="!data.changes.length" class="text-soft">لسه مفيش تسجيل يومي.</li>
                    </ul>
                </section>
            </aside>
        </div>
    </div>
</template>

<style scoped>
@reference "../../css/app.css";
.c { @apply text-start px-3 py-2 border-b border-line; }
</style>
