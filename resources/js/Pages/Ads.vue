<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AdDialog from '../Components/AdDialog.vue';
import DateRange from '../Components/DateRange.vue';
import Notice from '../Components/Notice.vue';
import StatusBadge from '../Components/StatusBadge.vue';
import Thumb from '../Components/Thumb.vue';
import { DASH, LEVELS, STATUS, currency, date, dec, int, pct, secs, targetingText, time } from '../format';

const props = defineProps({ filters: Object, crumbs: Object, configured: Boolean, account: Object, report: Object, sync: Object, formats: Array, hasSales: Boolean });
const viewing = ref(null), gallery = ref(false);
const page = usePage();
const tz = page.props.timezone;
const cur = computed(() => currency(props.account?.currency));

const search = ref(''), status = ref(''), sort = ref({ key: 'spend', dir: -1 });

const columns = computed(() => [
    { key: 'budget', label: 'الميزانية', value: (r) => r.budget?.amount ?? null },
    { key: 'spend', label: 'الصرف', fmt: dec, sum: true },
    { key: 'impressions', label: 'الظهور', fmt: int, sum: true },
    { key: 'reach', label: 'الوصول', fmt: int, hint: 'رقم الفترة كلها من Meta، مش مجموع الأيام' },
    { key: 'frequency', label: 'التكرار', fmt: dec },
    { key: 'cpm', label: 'CPM', fmt: dec, total: (t) => ratio(t.spend * 1000, t.impressions) },
    { key: 'link_ctr', label: 'CTR للرابط', fmt: pct, total: (t) => ratio(t.link_clicks * 100, t.impressions) },
    { key: 'link_clicks', label: 'نقرات الرابط', fmt: int, sum: true },
    { key: 'conversations', label: 'محادثات بدأت', fmt: int, sum: true },
    { key: 'purchases', label: 'مشتريات Meta', fmt: int, sum: true },
    ...(props.hasSales ? [{ key: 'orders', label: 'أوردرات الشيت', fmt: int, sum: true, hint: 'بيع كامل أو تقسيط جديد، من غير تكملة الأقساط' }, { key: 'collected', label: 'المحصل من الشيت', fmt: dec, sum: true }] : []),
    { key: 'video_3s', label: 'مشاهدات 3 ث', fmt: int, sum: true },
    { key: 'thruplays', label: 'ThruPlay', fmt: int, sum: true },
    { key: 'video_p25', label: '25%', fmt: int, sum: true },
    { key: 'video_p50', label: '50%', fmt: int, sum: true },
    { key: 'video_p75', label: '75%', fmt: int, sum: true },
    { key: 'video_p100', label: '100%', fmt: int, sum: true },
    { key: 'avg_watch', label: 'متوسط المشاهدة', fmt: secs },
    { key: 'start', label: 'تاريخ البدء', value: (r) => r.start, fmt: (v) => date(v, tz) },
    ...(props.filters.level === 'campaign' ? [] : [{ key: 'targeting', label: 'الاستهداف', value: (r) => targetingText(r.targeting), wide: true }]),
]);
const ratio = (a, b) => (b ? a / b : null);
const val = (c, r) => (c.value ? c.value(r) : r[c.key]);

const statuses = computed(() => [...new Set(props.report.rows.map((r) => r.status))].filter(Boolean));
const rows = computed(() => {
    const q = search.value.trim().toLowerCase();
    const col = columns.value.find((c) => c.key === sort.value.key) ?? { key: sort.value.key };
    return props.report.rows
        .filter((r) => (!q || r.name.toLowerCase().includes(q)) && (!status.value || r.status === status.value))
        .sort((a, b) => {
            const x = val(col, a), y = val(col, b);
            if (x == null || y == null) return (x == null) - (y == null); // الفاضي دايماً تحت
            return (typeof x === 'string' ? x.localeCompare(y, 'ar') : x - y) * sort.value.dir;
        });
});
const filtered = computed(() => Boolean(search.value.trim() || status.value));
const totals = computed(() => {
    const t = {};
    for (const c of columns.value.filter((c) => c.sum)) {
        const v = rows.value.map((r) => r[c.key]).filter((v) => v != null);
        t[c.key] = v.length ? v.reduce((a, b) => a + b, 0) : null;
    }
    for (const c of columns.value.filter((c) => c.total)) t[c.key] = c.total(t);
    // إجمالي الوصول من Meta لكل الصفوف، فمينفعش مع فلتر.
    if (!filtered.value) Object.assign(t, props.report.total);
    return t;
});
const setSort = (key) => (sort.value = { key, dir: sort.value.key === key ? -sort.value.dir : -1 });

const go = (changes) => {
    const f = { ...props.filters, ...changes };
    const data = Object.fromEntries(['level', 'campaign', 'adset', 'since', 'until'].filter((k) => f[k]).map((k) => [k, f[k]]));
    router.get('/', data, { preserveState: true, preserveScroll: true });
};
const tab = (level) => go({ level, ...(level === 'campaign' ? { campaign: null, adset: null } : level === 'adset' ? { adset: null } : {}) });
const drill = (r) => {
    status.value = ''; search.value = '';
    props.filters.level === 'campaign' ? go({ level: 'adset', campaign: r.id }) : go({ level: 'ad', campaign: r.campaign?.id, adset: r.id });
};
const detail = (r) => `/items/${r.id}?since=${props.filters.since}&until=${props.filters.until}`;

const refreshing = ref(false);
const refresh = () => router.post('/sync', {}, { preserveScroll: true, preserveState: true, onStart: () => (refreshing.value = true), onFinish: () => (refreshing.value = false) });

let timer;
const poll = () => {
    if ((props.sync.active || props.report.period.pending) && !document.hidden) router.reload({ only: ['report', 'sync', 'account'] });
};
onMounted(() => (timer = setInterval(poll, 5000)));
onBeforeUnmount(() => clearInterval(timer));

const kpis = computed(() => [
    ['الصرف', dec(totals.value.spend), cur.value], ['محادثات بدأت', int(totals.value.conversations)], ['الظهور', int(totals.value.impressions)],
    ['الوصول', int(totals.value.reach)], ['نقرات الرابط', int(totals.value.link_clicks)], ['CTR للرابط', pct(totals.value.link_ctr)], ['مشتريات Meta', int(totals.value.purchases)],
]);
const mismatch = computed(() => props.account?.timezone_name && props.account.timezone_name !== tz);
</script>

<template>
    <Head :title="LEVELS[filters.level]" />

    <div v-if="!configured" class="card p-8 max-w-xl mx-auto mt-10">
        <h1 class="text-xl font-bold mb-2">اربط حساب Meta عشان تبدأ</h1>
        <p class="text-soft mb-4">محتاج Access Token بصلاحية ads_read ورقم الحساب الإعلاني.</p>
        <Link href="/settings" class="btn btn-main">افتح الإعدادات</Link>
    </div>

    <div v-else class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <div class="me-auto">
                <h1 class="text-xl font-bold">{{ account?.name || 'الإعلانات' }}</h1>
                <p class="text-soft">
                    <template v-if="sync.active?.status === 'waiting'">Meta طلبت نهدّي، هنكمل {{ time(sync.active.resume_at, tz) }} (خطوة {{ sync.active.done }} من {{ sync.active.total }})</template>
                    <template v-else-if="sync.active">بنحدّث دلوقتي: خطوة {{ sync.active.done }} من {{ sync.active.total }}</template>
                    <template v-else>آخر تحديث: {{ sync.last_success ? time(sync.last_success, tz) : 'لسه محصلش' }}</template>
                </p>
            </div>
            <DateRange v-bind="{ since: filters.since, until: filters.until, today: filters.today }" @change="go" />
            <button class="btn btn-main" :disabled="refreshing || !!sync.active" @click="refresh">حدّث الآن</button>
        </div>

        <Notice v-if="page.props.flash && !page.props.flash.ok" kind="bad">{{ page.props.flash.text }}</Notice>
        <Notice v-if="sync.error" kind="bad">آخر تحديث فشل: {{ sync.error }}</Notice>
        <Notice v-if="sync.warnings.length" kind="warn">بعض التقسيمات متحدثتش: {{ sync.warnings[0] }}</Notice>
        <Notice v-if="mismatch" kind="warn">توقيت الحساب الإعلاني {{ account.timezone_name }} مش {{ tz }}، فبداية اليوم في أرقام Meta هتختلف عن الشيت.</Notice>

        <dl class="card grid grid-cols-2 sm:grid-cols-4 xl:grid-cols-7 gap-px bg-line overflow-hidden">
            <div v-for="[label, value, unit] in kpis" :key="label" class="bg-card px-4 py-3 last:col-span-2 xl:last:col-span-1">
                <dt class="text-soft">{{ label }}</dt>
                <dd class="text-lg font-bold"><span class="num">{{ value }}</span> <span v-if="unit" class="text-xs font-medium text-soft">{{ unit }}</span></dd>
            </div>
        </dl>

        <section class="card overflow-hidden">
            <div class="flex flex-wrap items-center gap-2 p-3 border-b border-line">
                <div class="flex rounded-md border border-line overflow-hidden" role="group" aria-label="المستوى">
                    <button v-for="(label, l) in LEVELS" :key="l" class="px-3 h-9 font-semibold" :aria-pressed="filters.level === l"
                        :class="filters.level === l ? 'bg-brand text-white' : 'hover:bg-tint'" @click="tab(l)">{{ label }}</button>
                </div>
                <input v-model="search" type="search" class="field !w-52 !h-9" placeholder="ابحث بالاسم" aria-label="ابحث بالاسم" />
                <select v-model="status" class="field !w-auto !h-9" aria-label="الحالة">
                    <option value="">كل الحالات</option>
                    <option v-for="s in statuses" :key="s" :value="s">{{ STATUS[s]?.[0] ?? s }}</option>
                </select>
                <div v-if="filters.level === 'ad'" class="flex rounded-md border border-line overflow-hidden" role="group" aria-label="طريقة العرض">
                    <button v-for="[g, l] in [[false, 'جدول'], [true, 'كريتيفات']]" :key="l" class="px-3 h-9 font-semibold" :aria-pressed="gallery === g" :class="gallery === g ? 'bg-tint text-brand-deep' : 'hover:bg-tint'" @click="gallery = g">{{ l }}</button>
                </div>
                <span class="text-soft">{{ rows.length }} نتيجة</span>
                <span v-if="report.period.pending" class="text-soft ms-auto">بنجيب الوصول والتكرار للفترة دي…</span>
                <span v-else-if="report.period.error" class="text-bad ms-auto">الوصول مش متاح: {{ report.period.error }}</span>
            </div>
            <nav v-if="filters.campaign || filters.adset" class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-line" aria-label="المسار">
                <button class="text-brand font-semibold hover:underline" @click="tab('campaign')">كل الحملات</button>
                <template v-if="filters.campaign"><span class="text-soft">/</span>
                    <button class="font-semibold hover:underline" :class="filters.adset ? 'text-brand' : ''" @click="go({ level: 'adset', adset: null })">{{ crumbs[filters.campaign] ?? filters.campaign }}</button></template>
                <template v-if="filters.adset"><span class="text-soft">/</span><span class="font-semibold">{{ crumbs[filters.adset] ?? filters.adset }}</span></template>
            </nav>

            <ul v-if="gallery && filters.level === 'ad'" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 p-4">
                <li v-for="r in rows" :key="r.id" class="min-w-0">
                    <button class="block w-full" :aria-label="`شوف الإعلان ${r.name}`" @click="viewing = r"><Thumb :src="r.thumb" :video="r.is_video" class="w-full aspect-square hover:opacity-85" /></button>
                    <Link :href="detail(r)" class="mt-2 font-semibold text-brand hover:underline line-clamp-2">{{ r.name || r.id }}</Link>
                    <StatusBadge :status="r.status" />
                    <p class="text-soft">صرف <b class="num text-ink">{{ dec(r.spend) }}</b>، <b class="num text-ink">{{ int(r.conversations) }}</b> محادثة<template v-if="hasSales">، <b class="num text-ink">{{ int(r.orders) }}</b> أوردر</template></p>
                </li>
                <li v-if="!rows.length" class="col-span-full text-soft py-4">{{ filtered ? 'مفيش نتايج بالفلتر ده.' : 'مفيش بيانات في الفترة دي.' }}</li>
            </ul>
            <div v-else class="overflow-auto max-h-[72vh]">
                <table class="w-full border-separate border-spacing-0">
                    <thead>
                        <tr class="text-start">
                            <th scope="col" class="th start-0 z-20 min-w-48 sm:min-w-72">
                                <button class="font-semibold" @click="setSort('name')">الاسم {{ sort.key === 'name' ? (sort.dir > 0 ? '↑' : '↓') : '' }}</button>
                            </th>
                            <th scope="col" class="th">الحالة</th>
                            <th v-for="c in columns" :key="c.key" scope="col" class="th" :title="c.hint" :aria-sort="sort.key === c.key ? (sort.dir > 0 ? 'ascending' : 'descending') : null">
                                <button class="font-semibold whitespace-nowrap" @click="setSort(c.key)">{{ c.label }} {{ sort.key === c.key ? (sort.dir > 0 ? '↑' : '↓') : '' }}</button>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.id" class="group">
                            <td class="td sticky start-0 bg-card group-hover:bg-tint z-10">
                                <div class="flex items-center gap-3">
                                    <button v-if="filters.level === 'ad'" class="shrink-0 flex" :aria-label="`شوف الإعلان ${r.name}`" title="شوف الإعلان" @click="viewing = r"><Thumb :src="r.thumb" :video="r.is_video" class="size-14 hover:opacity-85" /></button>
                                    <div class="min-w-0">
                                        <Link v-if="filters.level === 'ad'" :href="detail(r)" class="font-semibold text-brand hover:underline line-clamp-2">{{ r.name || r.id }}</Link>
                                        <template v-else>
                                            <button class="font-semibold text-brand hover:underline text-start line-clamp-2" @click="drill(r)">{{ r.name || r.id }}</button>
                                            <Link :href="detail(r)" class="text-xs text-soft hover:text-ink hover:underline">التفاصيل</Link>
                                        </template>
                                    </div>
                                </div>
                            </td>
                            <td class="td"><StatusBadge :status="r.status" /></td>
                            <td v-for="c in columns" :key="c.key" class="td whitespace-nowrap">
                                <template v-if="c.key === 'budget'">
                                    <template v-if="r.budget"><span class="num">{{ dec(r.budget.amount) }}</span>
                                        <span class="block text-xs text-soft">{{ r.budget.type === 'daily' ? 'يومي' : 'إجمالي' }}{{ r.budget.from === 'campaign' ? ' على الحملة' : r.budget.from === 'adset' ? ' على المجموعة' : '' }}</span></template>
                                    <template v-else>{{ DASH }}</template>
                                </template>
                                <span v-else-if="c.wide" class="block max-w-72 truncate" :title="val(c, r)">{{ val(c, r) }}</span>
                                <span v-else :class="c.key !== 'start' && 'num'">{{ c.fmt(val(c, r)) }}</span>
                            </td>
                        </tr>
                        <tr v-if="!rows.length"><td class="td text-soft !py-8" :colspan="columns.length + 2">{{ filtered ? 'مفيش نتايج بالفلتر ده.' : 'مفيش بيانات في الفترة دي.' }}</td></tr>
                    </tbody>
                    <tfoot v-if="rows.length">
                        <tr class="font-bold">
                            <td class="tf start-0 z-20">الإجمالي</td><td class="tf"></td>
                            <td v-for="c in columns" :key="c.key" class="tf whitespace-nowrap"><span v-if="c.sum || c.total || c.key === 'reach' || c.key === 'frequency'" class="num">{{ c.fmt(totals[c.key]) }}</span></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
        <p class="text-soft">كل المبالغ بـ {{ cur }}. "{{ DASH }}" معناها إن الرقم مش متاح أو الإعلان مفيهوش فيديو.</p>
        <AdDialog v-if="viewing" :ad="viewing" :formats="formats" @close="viewing = null" />
    </div>
</template>

<style scoped>
@reference "../../css/app.css";
.th { @apply sticky top-0 z-10 bg-page border-b border-line px-3 h-11 text-start; }
.td { @apply border-b border-line px-3 py-2 align-middle group-hover:bg-tint; }
.tf { @apply sticky bottom-0 z-10 bg-page border-t border-line px-3 h-11; }
</style>
