<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AdPreview from '../Components/AdPreview.vue';
import DateRange from '../Components/DateRange.vue';
import Decision from '../Components/Decision.vue';
import DayBars from '../Components/DayBars.vue';
import Explain from '../Components/Explain.vue';
import Funnel from '../Components/Funnel.vue';
import Notes from '../Components/Notes.vue';
import Notice from '../Components/Notice.vue';
import StatusBadge from '../Components/StatusBadge.vue';
import TagEditor from '../Components/TagEditor.vue';
import { DASH, LEVEL_ONE, STATUS, currency, date, day, dec, int, keyName, pct, secs, targetingText } from '../format';

const props = defineProps({ filters: Object, account: Object, data: Object, formats: Array, tagOptions: Object });
const tz = usePage().props.timezone;
const e = computed(() => props.data.entity);
const cur = computed(() => currency(props.account?.currency));
const range = computed(() => `since=${props.filters.since}&until=${props.filters.until}`);
const change = (r) => router.get(`/items/${e.value.id}`, r, { preserveState: true, preserveScroll: true });

let timer;
onMounted(() => (timer = setInterval(() => props.data.period.pending && !document.hidden && router.reload({ only: ['data'] }), 5000)));
onBeforeUnmount(() => clearInterval(timer));

const stats = computed(() => {
    const v = e.value;
    return [
        ['الصرف', dec(v.spend)], ['محادثات بدأت', int(v.conversations)], ['تكلفة المحادثة', dec(v.cost_per_conversation)], ['أوردرات الشيت', int(v.orders)], ['تكلفة البيع', dec(v.cost_per_order)],
        ['الإيراد', dec(v.collected)], ['ROAS', dec(v.roas)], ['نسبة الإغلاق', pct(v.close_rate)], ['كلمونا ولم يشتروا (تقريبي)', int(v.not_bought)], ['مشتريات Meta', `${int(v.purchases)}${v.orders_diff ? ` (${v.orders_diff > 0 ? '+' : ''}${v.orders_diff})` : ''}`],
        ['المحادثات ÷ الظهور', pct(v.conv_rate_impressions)], ['المحادثات ÷ النقرات', pct(v.conv_rate_clicks)], ['الظهور', int(v.impressions)], ['الوصول', int(v.reach)], ['التكرار', dec(v.frequency)],
        ['CPM', dec(v.cpm)], ['CTR للرابط', pct(v.link_ctr)], ['نقرات الرابط', int(v.link_clicks)], ['Hook rate', pct(v.hook_rate)], ['Hold rate', pct(v.hold_rate)],
    ];
});
const video = computed(() => [
    ['3 ثواني', int(e.value.video_3s)], ['25%', int(e.value.video_p25)], ['50%', int(e.value.video_p50)], ['75%', int(e.value.video_p75)], ['100%', int(e.value.video_p100)],
    ['ThruPlay', int(e.value.thruplays)], ['متوسط المشاهدة', secs(e.value.avg_watch)],
]);

const kind = ref('age_gender');
const kinds = { age_gender: ['العمر والنوع', 'العمر', 'النوع'], placement: ['المنصة والمكان', 'المنصة', 'مكان الظهور'], region: ['المحافظة', 'المحافظة', null] };
const parts = computed(() => props.data.breakdowns[kind.value] ?? []);
const maxSpend = computed(() => Math.max(...parts.value.map((p) => p.spend), 0) || 1);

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

        <div v-if="e.decision" class="card p-4"><Decision :decision="e.decision" full /></div>

        <dl class="card grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-px bg-line overflow-hidden">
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

                <Funnel :funnel="data.funnel" class="card p-4" />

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
                    <h2 class="font-bold text-base">الإعلان زي ما المستخدم بيشوفه</h2>
                    <AdPreview :ad="e" :formats="formats" />
                    <Explain :ad-id="e.id" :since="filters.since" :until="filters.until" />
                </section>

                <section v-if="e.level === 'ad'" class="card p-4"><h2 class="font-bold text-base mb-2">Tags</h2><TagEditor :ad-id="e.id" :tags="data.tags" :options="tagOptions" /></section>

                <Notes :entity-id="e.id" :notes="data.notes" :today="filters.today" class="card p-4" />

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
