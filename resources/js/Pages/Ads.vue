<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AdDialog from '../Components/AdDialog.vue';
import ColumnsDialog from '../Components/ColumnsDialog.vue';
import DateRange from '../Components/DateRange.vue';
import Decision from '../Components/Decision.vue';
import Notice from '../Components/Notice.vue';
import StatusBadge from '../Components/StatusBadge.vue';
import Thumb from '../Components/Thumb.vue';
import { PRESETS, allColumns, toCsv, totalsOf, value as val } from '../columns';
import { DASH, LEVELS, STATUS, currency, dec, int, pct, time } from '../format';

const props = defineProps({ filters: Object, crumbs: Object, configured: Boolean, account: Object, report: Object, sync: Object, formats: Array, hasSales: Boolean, courses: Object, views: Array, hasTarget: Boolean, unlinked: Number });
const viewing = ref(null), gallery = ref(false);
const page = usePage();
const tz = page.props.timezone;
const cur = computed(() => currency(props.account?.currency));

const search = ref(''), status = ref(''), sort = ref({ key: 'spend', dir: -1 });

const all = computed(() => allColumns(tz).filter((c) => !c.levels || c.levels.includes(props.filters.level)));
const load = () => { try { return JSON.parse(localStorage.getItem('ads-columns')) || null; } catch { return null; } };
const keys = ref(load() ?? PRESETS.main[1]), view = ref(''), editing = ref(false), naming = ref(false), viewName = ref(''), picked = ref([]);
const columns = computed(() => keys.value.map((k) => all.value.find((c) => c.key === k)).filter(Boolean));
const setKeys = (k) => { keys.value = k; try { localStorage.setItem('ads-columns', JSON.stringify(k)); } catch { /* التخزين مقفول */ } };
const applyView = () => {
    const v = view.value;
    if (PRESETS[v]) return setKeys(PRESETS[v][1]);
    const saved = props.views.find((x) => String(x.id) === v)?.config;
    if (saved) { setKeys(saved.columns); sort.value = { ...saved.sort, dir: +saved.sort.dir }; status.value = saved.status ?? ''; }
};
const saveView = () => router.post('/views', { name: viewName.value, config: { columns: keys.value, sort: sort.value, status: status.value } }, { preserveScroll: true, preserveState: true, onSuccess: () => { naming.value = false; view.value = String(props.views.find((v) => v.name === viewName.value.trim())?.id ?? ''); viewName.value = ''; } });
const deleteView = () => window.confirm('تمسح الـ View ده؟') && router.delete(`/views/${view.value}`, { preserveScroll: true, preserveState: true, onSuccess: () => (view.value = '') });
const exportCsv = () => {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([toCsv(rows.value, columns.value)], { type: 'text/csv;charset=utf-8' }));
    a.download = `ads-${props.filters.level}-${props.filters.since}-${props.filters.until}.csv`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
};
const compare = () => router.get('/compare', { ids: picked.value.join(','), since: props.filters.since, until: props.filters.until });

const statuses = computed(() => [...new Set(props.report.rows.map((r) => r.status))].filter(Boolean));
const rows = computed(() => {
    const q = search.value.trim().toLowerCase();
    const col = allColumns(tz).find((c) => c.key === sort.value.key) ?? { key: sort.value.key };
    return props.report.rows
        .filter((r) => (!q || `${r.name} ${Object.values(r.tags ?? {}).join(' ')}`.toLowerCase().includes(q)) && (!status.value || r.status === status.value))
        .sort((a, b) => {
            const x = val(col, a), y = val(col, b);
            if (x == null || y == null) return (x == null) - (y == null); // الفاضي دايماً تحت
            return (typeof x === 'string' ? x.localeCompare(y, 'ar') : x - y) * sort.value.dir;
        });
});
const filtered = computed(() => Boolean(search.value.trim() || status.value));
const totals = computed(() => {
    const t = totalsOf(rows.value, all.value);
    // إجمالي الوصول من Meta لكل الصفوف، فمينفعش مع فلتر.
    if (!filtered.value && !props.filters.course) Object.assign(t, props.report.total);
    return t;
});
const setSort = (key) => (sort.value = { key, dir: sort.value.key === key ? -sort.value.dir : -1 });

const go = (changes) => {
    const f = { ...props.filters, ...changes };
    const data = Object.fromEntries(['level', 'campaign', 'adset', 'since', 'until', 'course'].filter((k) => f[k]).map((k) => [k, f[k]]));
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
    if ((props.sync.active || props.report.period.pending) && !document.hidden) router.reload({ only: ['report', 'sync', 'account', 'unlinked'] });
};
onMounted(() => (timer = setInterval(poll, 5000)));
onBeforeUnmount(() => clearInterval(timer));

const kpis = computed(() => {
    const t = totals.value;
    return [
        ['الصرف', dec(t.spend), cur.value], ['محادثات بدأت', int(t.conversations)], ['تكلفة المحادثة', dec(t.cost_per_conversation), cur.value],
        ...(props.hasSales
            ? [['أوردرات الشيت', int(t.orders)], ['تكلفة البيع', dec(t.cost_per_order), cur.value], ['الإيراد', dec(t.collected), cur.value], ['ROAS', dec(t.roas)]]
            : [['الظهور', int(t.impressions)], ['الوصول', int(t.reach)], ['CTR للرابط', pct(t.link_ctr)], ['مشتريات Meta', int(t.purchases)]]),
    ];
});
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
        <Notice v-if="sync.worker === 'idle'" kind="warn">التحديث مستني ومفيش حاجة بتنفذه. افتح Terminal في فولدر المشروع وشغّل <b dir="ltr">php artisan queue:work</b> وسيب النافذة مفتوحة.</Notice>
        <Notice v-else-if="sync.worker === 'slow'" kind="warn">الخطوة دي بقالها أكتر من 5 دقايق. لو نافذة <b dir="ltr">queue:work</b> مقفولة، افتحها وهتكمل لوحدها خلال ربع ساعة.</Notice>
        <Notice v-if="sync.error" kind="bad">آخر تحديث فشل {{ time(sync.error_at, tz) }}: {{ sync.error }}<span class="block font-normal"><template v-if="sync.last_success">الأرقام اللي ظاهرة من {{ time(sync.last_success, tz) }}. </template>اضغط "حدّث الآن" عشان تجرب تاني.</span></Notice>
        <Notice v-if="sync.warnings.length" kind="warn">بعض التقسيمات متحدثتش: {{ sync.warnings[0] }}</Notice>
        <Notice v-if="mismatch" kind="warn">توقيت الحساب الإعلاني {{ account.timezone_name }} مش {{ tz }}، فبداية اليوم في أرقام Meta هتختلف عن الشيت.</Notice>

        <Notice v-if="hasSales && !hasTarget" kind="info">عشان القرار المقترح يظهر، <Link href="/settings#rules" class="underline font-bold">حدد تكلفة البيع المستهدفة</Link>.</Notice>
        <Notice v-if="unlinked" kind="warn">فيه {{ unlinked }} كود ليه أوردرات ومش مربوط بإعلان، فأوردراته مش ظاهرة هنا والقرارات ممكن تتأثر. <Link href="/sales" class="underline font-bold">اربطهم</Link></Notice>
        <Notice v-if="filters.course" kind="info">الأوردرات والإيراد لكورس "{{ courses[filters.course] }}" بس، لكن الصرف هو صرف الإعلان كله، والقرار مش بيظهر مع الفلتر ده.</Notice>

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
                <select v-if="Object.keys(courses).length" class="field !w-auto !h-9 max-w-48" aria-label="الكورس" :value="filters.course ?? ''" @change="go({ course: $event.target.value || null })">
                    <option value="">كل الكورسات</option><option v-for="(n, k) in courses" :key="k" :value="k">{{ n }}</option>
                </select>
                <div v-if="filters.level === 'ad'" class="flex rounded-md border border-line overflow-hidden" role="group" aria-label="طريقة العرض">
                    <button v-for="[g, l] in [[false, 'جدول'], [true, 'كريتيفات']]" :key="l" class="px-3 h-9 font-semibold" :aria-pressed="gallery === g" :class="gallery === g ? 'bg-tint text-brand-deep' : 'hover:bg-tint'" @click="gallery = g">{{ l }}</button>
                </div>
                <span class="text-soft">{{ rows.length }} نتيجة</span>
                <span v-if="report.period.pending" class="text-soft ms-auto">بنجيب الوصول والتكرار للفترة دي…</span>
                <span v-else-if="report.period.error" class="text-bad ms-auto">الوصول مش متاح: {{ report.period.error }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-line">
                <select v-model="view" class="field !w-auto !h-9 max-w-56" aria-label="View" @change="applyView">
                    <option value="" disabled>اختار View</option>
                    <optgroup label="جاهزة"><option v-for="(p, k) in PRESETS" :key="k" :value="k">{{ p[0] }}</option></optgroup>
                    <optgroup v-if="views.length" label="المحفوظة"><option v-for="v in views" :key="v.id" :value="String(v.id)">{{ v.name }}</option></optgroup>
                </select>
                <button v-if="view && !PRESETS[view]" class="btn text-bad" @click="deleteView">امسح الـ View</button>
                <button class="btn" @click="editing = true">الأعمدة</button>
                <form v-if="naming" class="flex gap-2" @submit.prevent="saveView"><input v-model="viewName" required maxlength="60" class="field !w-40 !h-9" placeholder="اسم الـ View" aria-label="اسم الـ View" /><button class="btn btn-main">احفظ</button><button type="button" class="btn" @click="naming = false">إلغاء</button></form>
                <button v-else class="btn" @click="naming = true">احفظ كـ View</button>
                <button class="btn" :disabled="!rows.length" @click="exportCsv">تصدير CSV</button>
                <template v-if="filters.level === 'ad'"><button class="btn" :class="picked.length > 1 && 'btn-main'" :disabled="picked.length < 2" @click="compare">قارن ({{ picked.length }})</button><span v-if="picked.length < 2" class="text-soft">علّم على إعلانين أو أكتر للمقارنة</span></template>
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
                            <th v-for="c in columns" :key="c.key" scope="col" class="th" :title="c.hint" :aria-sort="sort.key === c.key ? (sort.dir > 0 ? 'ascending' : 'descending') : null">
                                <button class="font-semibold whitespace-nowrap" @click="setSort(c.key)">{{ c.label }} {{ sort.key === c.key ? (sort.dir > 0 ? '↑' : '↓') : '' }}</button>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.id" class="group">
                            <td class="td sticky start-0 bg-card group-hover:bg-tint z-10">
                                <div class="flex items-center gap-3">
                                    <input v-if="filters.level === 'ad'" v-model="picked" type="checkbox" :value="r.id" :disabled="picked.length >= 6 && !picked.includes(r.id)" :aria-label="`قارن ${r.name}`" class="size-4 shrink-0" />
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
                            <td v-for="c in columns" :key="c.key" class="td whitespace-nowrap">
                                <StatusBadge v-if="c.key === 'status'" :status="r.status" />
                                <Decision v-else-if="c.key === 'decision'" :decision="r.decision" />
                                <template v-else-if="c.key === 'budget'">
                                    <template v-if="r.budget"><span class="num">{{ dec(r.budget.amount) }}</span>
                                        <span class="block text-xs text-soft">{{ r.budget.type === 'daily' ? 'يومي' : 'إجمالي' }}{{ r.budget.from === 'campaign' ? ' على الحملة' : r.budget.from === 'adset' ? ' على المجموعة' : '' }}</span></template>
                                    <template v-else>{{ DASH }}</template>
                                </template>
                                <span v-else-if="c.wide" class="block max-w-72 truncate" :title="val(c, r)">{{ val(c, r) }}</span>
                                <span v-else-if="c.text">{{ c.fmt ? c.fmt(val(c, r)) : (val(c, r) ?? DASH) }}</span>
                                <span v-else class="num" :class="c.key === 'orders_diff' && r.orders_diff && 'font-bold rounded bg-warn-tint text-warn px-1.5'">{{ c.fmt(val(c, r)) }}</span>
                            </td>
                        </tr>
                        <tr v-if="!rows.length"><td class="td text-soft !py-8" :colspan="columns.length + 1">{{ filtered ? 'مفيش نتايج بالفلتر ده.' : 'مفيش بيانات في الفترة دي.' }}</td></tr>
                    </tbody>
                    <tfoot v-if="rows.length">
                        <tr class="font-bold">
                            <td class="tf start-0 z-20">الإجمالي</td>
                            <td v-for="c in columns" :key="c.key" class="tf whitespace-nowrap"><span v-if="c.sum || c.total || c.meta" class="num">{{ c.fmt(totals[c.key]) }}</span></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
        <p class="text-soft">كل المبالغ بـ {{ cur }}. "{{ DASH }}" معناها إن الرقم مش متاح أو الإعلان مفيهوش فيديو.</p>
        <ColumnsDialog v-if="editing" :columns="all" :selected="columns.map((c) => c.key)" @close="editing = false" @apply="(k) => { setKeys(k); view = ''; editing = false; }" />
        <AdDialog v-if="viewing" :ad="viewing" :formats="formats" :since="filters.since" :until="filters.until" @close="viewing = null" />
    </div>
</template>

<style scoped>
@reference "../../css/app.css";
.th { @apply sticky top-0 z-10 bg-page border-b border-line px-3 h-11 text-start; }
.td { @apply border-b border-line px-3 py-2 align-middle group-hover:bg-tint; }
.tf { @apply sticky bottom-0 z-10 bg-page border-t border-line px-3 h-11; }
</style>
