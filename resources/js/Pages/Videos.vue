<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AdDialog from '../Components/AdDialog.vue';
import DateRange from '../Components/DateRange.vue';
import Decision from '../Components/Decision.vue';
import Notice from '../Components/Notice.vue';
import StatusBadge from '../Components/StatusBadge.vue';
import Thumb from '../Components/Thumb.vue';
import { toCsv } from '../columns';
import { STATUS, currency, dec, int, keyName } from '../format';
import { CTAS, OBJECTIVES, OPS, RANK, RANKINGS, passes, ready, videoGroups } from '../videoMetrics';

const props = defineProps({ filters: Object, account: Object, formats: Array, hasSales: Boolean, report: Object, options: Object });
const cur = computed(() => currency(props.account?.currency));

// المبيعات مش متقسمة بالمكان أو السن، فبتختفي مع فلتر الشريحة.
const salesOn = computed(() => props.hasSales && !props.filters.slice);
const groups = computed(() => videoGroups(usePage().props.timezone).filter((g) => salesOn.value || !g.sales));
const M = computed(() => Object.fromEntries(groups.value.flatMap((g) => g.items).map((c) => [c.key, c])));
const pick = (keys) => keys.map((k) => M.value[k]).filter(Boolean);
const quick = computed(() => pick(['video_3s', 'thruplays', 'hook_rate', 'hold_rate', 'link_ctr', 'roas', 'profit', 'orders', 'collected', 'conversations', 'spend']));
const MAIN = ['video_3s', 'thruplays', 'hook_rate', 'hold_rate', 'link_ctr', 'conversations', 'spend', 'collected', 'roas', 'orders', 'cost_per_order', 'cost_per_conversation'];
// أي مؤشر مستخدم في الترتيب أو الفلتر بيظهر على الكارت من غير ما تفتح التفاصيل.
const main = computed(() => pick([...new Set([...MAIN, sort.value.key, ...used.value.map((f) => f.key)])]));
const more = computed(() => groups.value.map((g) => ({ ...g, items: g.items.filter((c) => c.key !== 'profit' && !main.value.includes(c)) })).filter((g) => g.items.length));

const RESULT = { win: ['كسبان', 'bg-tint text-good'], loss: ['خسران', 'bg-bad-tint text-bad'], even: ['متعادل', 'bg-warn-tint text-warn'], unknown: ['مبيعاته مش معروفة', 'bg-warn-tint text-warn'], idle: ['ماصرفش في الفترة دي', 'bg-page text-soft'] };
const SEGMENT = { HH: 'مشاهدة عالية ومبيعات عالية', HL: 'مشاهدة عالية ومبيعات قليلة', LH: 'مشاهدة قليلة ومبيعات عالية', LL: 'مشاهدة قليلة ومبيعات قليلة' };

const picks = () => ({ status: '', result: '', segment: '', objective: '', cta: '', ...Object.fromEntries(Object.keys(RANKINGS).map((k) => [k, ''])) });
const search = ref(''), by = ref(picks()), rules = ref([]), wanted = ref({ key: 'video_3s', dir: -1 }), viewing = ref(null);
const sort = computed(() => (M.value[wanted.value.key] ? wanted.value : { key: 'video_3s', dir: -1 }));
const setSort = (key) => (wanted.value = { key, dir: M.value[key]?.best === 'low' ? 1 : -1 });
const used = computed(() => rules.value.filter((f) => ready(f) && M.value[f.key]));
const addRule = () => rules.value.push({ key: salesOn.value ? 'roas' : 'video_3s', op: 'gte', a: '', b: '' });
const active = computed(() => Object.entries(by.value).filter(([k, v]) => v && (salesOn.value || !['result', 'segment'].includes(k))));
const local = computed(() => Boolean(search.value.trim() || active.value.length || used.value.length));
const filtered = computed(() => Boolean(local.value || rules.value.length || props.filters.campaign || props.filters.adset || props.filters.slice));
const clear = () => {
    search.value = ''; by.value = picks(); rules.value = [];
    if (props.filters.campaign || props.filters.adset || props.filters.slice) go({ campaign: null, adset: null, slice: null });
};
const has = (r, k, v) => (['objective', 'cta'].includes(k) ? r.ads.some((a) => a[k] === v) : r[k] === v);
const values = (k) => [...new Set(props.report.rows.flatMap((r) => (['objective', 'cta'].includes(k) ? r.ads.map((a) => a[k]) : [r[k]])))].filter(Boolean);
const selects = computed(() => [['status', 'الحالة', 'كل الحالات', (v) => STATUS[v]?.[0] ?? v], ['objective', 'هدف الحملة', 'كل الأهداف', (v) => OBJECTIVES[v] ?? v], ['cta', 'زرار الإعلان', 'كل الزراير', (v) => CTAS[v] ?? v],
    ...Object.entries(RANKINGS).map(([k, l]) => [k, l, `${l}: الكل`, (v) => RANK[v] ?? v])].map(([key, label, all, name]) => ({ key, label, all, name, values: values(key) })).filter((x) => x.values.length || by.value[x.key]));
const rows = computed(() => {
    const q = search.value.trim().toLowerCase(), { key, dir } = sort.value;
    return props.report.rows
        .filter((r) => (!q || r.ads.map((a) => `${a.name} ${a.campaign ?? ''}`).join(' ').toLowerCase().includes(q)) && active.value.every(([k, v]) => has(r, k, v)) && used.value.every((f) => passes(f, r)))
        .sort((a, b) => {
            const x = a[key], y = b[key];
            return x == null || y == null ? (x == null) - (y == null) : (x - y) * dir; // الفاضي دايماً تحت
        });
});
const adsets = computed(() => props.options.adsets.filter((a) => !props.filters.campaign || a.campaign_id === props.filters.campaign));
const slices = computed(() => {
    const s = props.options.slices, uniq = (rows, k) => [...new Set((rows ?? []).map((r) => r[k]))].sort();
    return [
        ['المنصة', uniq(s.placement, 'key1').map((v) => [`placement|${v}|*`, keyName(v)])],
        ['مكان الظهور', (s.placement ?? []).map((r) => [`placement|${r.key1}|${r.key2}`, `${keyName(r.key1)}: ${keyName(r.key2)}`])],
        ['السن', uniq(s.age_gender, 'key1').map((v) => [`age_gender|${v}|*`, v])],
        ['النوع', uniq(s.age_gender, 'key2').map((v) => [`age_gender|*|${v}`, keyName(v)])],
        ['السن والنوع', (s.age_gender ?? []).map((r) => [`age_gender|${r.key1}|${r.key2}`, `${keyName(r.key2)} ${r.key1}`])],
        ['المحافظة', uniq(s.region, 'key1').map((v) => [`region|${v}|*`, v])],
    ].filter(([, o]) => o.length);
});
const count = (key, v) => props.report.rows.filter((r) => r[key] === v).length;
const kpis = computed(() => {
    const sum = (k) => rows.value.reduce((t, r) => t + (r[k] ?? 0), 0);
    return [['فيديوهات', int(rows.value.length)], ['مشاهدات 3 ث', int(sum('video_3s'))], ['مشاهدات 15 ث', int(sum('thruplays'))], ['الصرف', dec(sum('spend')), cur.value],
        ...(salesOn.value ? [['أوردرات', int(sum('orders'))], ['الإيراد', dec(sum('collected')), cur.value], ['ROAS', sum('spend') ? dec(sum('collected') / sum('spend')) : '—']] : [['محادثات', int(sum('conversations'))]])];
});
const exportCsv = () => {
    const cols = [...(salesOn.value ? [{ key: 'result', label: 'النتيجة', value: (r) => RESULT[r.result][0] }] : []), ...groups.value.flatMap((g) => g.items)];
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([toCsv(rows.value, cols)], { type: 'text/csv;charset=utf-8' }));
    a.download = `videos-${props.filters.since}-${props.filters.until}.csv`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
};
const go = (changes) => {
    const f = { ...props.filters, ...changes };
    router.get('/videos', Object.fromEntries(['since', 'until', 'campaign', 'adset', 'slice'].filter((k) => f[k]).map((k) => [k, f[k]])), { preserveState: true, preserveScroll: true });
};
const detail = (id) => `/items/${id}?since=${props.filters.since}&until=${props.filters.until}`;
let timer;
onMounted(() => (timer = setInterval(() => props.report.period.pending && !document.hidden && router.reload({ only: ['report'] }), 5000)));
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <Head title="الفيديوهات" />
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-xl font-bold me-auto">الفيديوهات</h1>
            <DateRange v-bind="{ since: filters.since, until: filters.until, today: filters.today }" @change="go" />
        </div>

        <Notice v-if="!hasSales" kind="info">عشان الربح والـ ROAS يظهروا، <Link href="/settings" class="underline font-bold">اربط شيت المبيعات</Link>.</Notice>
        <Notice v-else-if="report.unattributed" kind="warn">فيه {{ int(report.unattributed) }} أوردر في الفترة دي من غير كود أو كوده مش مربوط بإعلان، فممكن يكون فيه فيديوهات أرباحها أعلى من اللي ظاهر. <Link href="/sales" class="underline font-bold">اربطهم</Link></Notice>

        <Notice v-if="filters.slice" kind="info">الأرقام دي للشريحة اللي اخترتها بس. مبيعات الشيت ونتيجة كسبان أو خسران مش بتظهر هنا، لأن الشيت مش بيقول العميل شاف الإعلان فين.</Notice>
        <Notice v-if="report.extras_pending" kind="info">بعض مؤشرات Meta (زي التفاعل وكل النقرات) لسه متجابتش لكل الفترة دي، فبتظهر "—". اضغط "حدّث الآن" من صفحة الإعلانات. الأيام الأقدم من 90 يوم مش بتتجاب.</Notice>

        <dl class="card grid grid-cols-2 sm:grid-cols-4 xl:grid-cols-7 gap-px bg-line overflow-hidden">
            <div v-for="[label, value, unit] in kpis" :key="label" class="bg-card px-4 py-3 last:col-span-2 xl:last:col-span-1">
                <dt class="text-soft">{{ label }}</dt>
                <dd class="text-lg font-bold"><span class="num">{{ value }}</span> <span v-if="unit" class="text-xs font-medium text-soft">{{ unit }}</span></dd>
            </div>
        </dl>

        <section class="card p-3 space-y-3">
            <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="الترتيب">
                <span class="font-semibold me-1">رتّب بـ:</span>
                <button v-for="c in quick" :key="c.key" class="rounded-md border px-2.5 h-8 font-semibold" :title="c.hint" :aria-pressed="sort.key === c.key"
                    :class="sort.key === c.key ? 'bg-brand border-brand text-white' : 'border-line hover:border-soft'" @click="setSort(c.key)">{{ c.label }}</button>
                <select class="field !w-auto !h-8" aria-label="رتّب بأي مؤشر" :value="sort.key" @change="setSort($event.target.value)">
                    <optgroup v-for="g in groups.filter((g) => !g.rank)" :key="g.label" :label="g.label"><option v-for="c in g.items" :key="c.key" :value="c.key">{{ c.label }}</option></optgroup>
                </select>
                <button class="btn !h-8" @click="wanted = { key: sort.key, dir: -sort.dir }">{{ sort.dir < 0 ? 'الأعلى الأول' : 'الأقل الأول' }}</button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <input v-model="search" type="search" class="field !w-52 !h-9" placeholder="ابحث بالاسم أو الحملة" aria-label="ابحث بالاسم أو الحملة" />
                <template v-if="salesOn">
                    <select v-model="by.result" class="field !w-auto !h-9" aria-label="النتيجة">
                        <option value="">كسبان وخسران</option><option v-for="(v, k) in RESULT" :key="k" :value="k">{{ v[0] }} ({{ count('result', k) }})</option>
                    </select>
                    <select v-model="by.segment" class="field !w-auto !h-9" aria-label="المشاهدة والمبيعات" title="عالية = متوسط فيديوهات الفترة أو أعلى">
                        <option value="">كل المشاهدات والمبيعات</option><option v-for="(v, k) in SEGMENT" :key="k" :value="k">{{ v }} ({{ count('segment', k) }})</option>
                    </select>
                </template>
                <select class="field !w-auto !h-9 max-w-56" aria-label="الحملة" :value="filters.campaign ?? ''" @change="go({ campaign: $event.target.value || null, adset: null })">
                    <option value="">كل الحملات</option><option v-for="c in options.campaigns" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <select class="field !w-auto !h-9 max-w-56" aria-label="المجموعة الإعلانية" :value="filters.adset ?? ''" @change="go({ adset: $event.target.value || null })">
                    <option value="">كل المجموعات</option><option v-for="a in adsets" :key="a.id" :value="a.id">{{ a.name }}</option>
                </select>
                <select class="field !w-auto !h-9 max-w-56" aria-label="المكان والجمهور" :value="filters.slice ?? ''" @change="go({ slice: $event.target.value || null })">
                    <option value="">كل الأماكن والجمهور</option>
                    <optgroup v-for="[label, list] in slices" :key="label" :label="label"><option v-for="[v, t] in list" :key="v" :value="v">{{ t }}</option></optgroup>
                </select>
                <select v-for="x in selects" :key="x.key" v-model="by[x.key]" class="field !w-auto !h-9 max-w-56" :aria-label="x.label">
                    <option value="">{{ x.all }}</option><option v-for="v in x.values" :key="v" :value="v">{{ x.name(v) }}</option>
                </select>
            </div>
            <div v-for="(f, i) in rules" :key="i" class="flex flex-wrap items-center gap-2">
                <select v-model="f.key" class="field !w-auto !h-9" aria-label="المؤشر">
                    <optgroup v-for="g in groups.filter((g) => !g.rank)" :key="g.label" :label="g.label"><option v-for="c in g.items" :key="c.key" :value="c.key">{{ c.label }}</option></optgroup>
                </select>
                <select v-model="f.op" class="field !w-auto !h-9" aria-label="الشرط"><option v-for="(l, k) in OPS" :key="k" :value="k">{{ l }}</option></select>
                <input v-model.number="f.a" type="number" step="any" dir="ltr" class="field !w-28 !h-9" aria-label="الرقم" />
                <template v-if="f.op === 'between'"><span class="text-soft">و</span><input v-model.number="f.b" type="number" step="any" dir="ltr" class="field !w-28 !h-9" aria-label="الرقم التاني" /></template>
                <button class="btn text-bad" @click="rules.splice(i, 1)">شيله</button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button class="btn" @click="addRule">+ فلتر بأي مؤشر</button>
                <button v-if="filtered" class="btn" @click="clear">امسح الفلاتر</button>
                <button class="btn" :disabled="!rows.length" @click="exportCsv">تصدير CSV</button>
            </div>
        </section>

        <p v-if="!rows.length" class="card p-6 text-soft">{{ filtered ? 'مفيش فيديوهات بالفلتر ده.' : 'مفيش فيديوهات في الفترة دي.' }}</p>
        <ul v-else class="grid sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4 gap-4 items-start">
            <li v-for="r in rows" :key="r.id" class="card overflow-hidden min-w-0">
                <button class="block w-full relative group" :aria-label="`شغّل ${r.name}`" @click="viewing = r">
                    <Thumb :src="r.thumb" video class="w-full aspect-video !block" />
                    <span class="absolute bottom-3 start-3 size-12 rounded-full bg-ink/60 group-hover:bg-ink/80 text-white grid place-items-center" aria-hidden="true"><svg viewBox="0 0 24 24" class="size-6 fill-current"><path d="M8 5v14l11-7z" /></svg></span>
                </button>
                <div v-if="salesOn" class="px-3 py-2 font-bold flex flex-wrap items-baseline gap-x-2" :class="RESULT[r.result][1]" :title="M.profit?.hint">
                    <span class="text-base">{{ RESULT[r.result][0] }}</span>
                    <span v-if="r.profit"><span class="num">{{ dec(Math.abs(r.profit)) }}</span> {{ cur }}</span>
                    <span v-if="r.segment" class="ms-auto text-xs font-medium">{{ SEGMENT[r.segment] }}</span>
                </div>
                <div class="p-3 space-y-3">
                    <div class="flex items-start gap-2">
                        <Link :href="detail(r.id)" class="font-semibold text-brand hover:underline line-clamp-2 me-auto min-w-0 break-words">{{ r.name || r.id }}</Link>
                        <StatusBadge :status="r.status" />
                    </div>
                    <p v-if="r.result === 'unknown'" class="text-soft text-xs">مفيش أوردر متسجل بكود الفيديو ده لحد دلوقتي، فمش هنقدر نقول كسبان ولا خسران.</p>
                    <dl class="grid grid-cols-3 gap-x-3 gap-y-2">
                        <div v-for="c in main" :key="c.key" :title="c.hint" class="rounded px-1.5 py-0.5" :class="sort.key === c.key && 'bg-tint'">
                            <dt class="text-xs text-soft">{{ c.label }}</dt><dd class="font-bold"><span class="num">{{ c.fmt(r[c.key]) }}</span></dd>
                        </div>
                    </dl>
                    <div v-if="r.decision" class="border-t border-line pt-2"><span class="text-xs text-soft">القرار المقترح حسب تكلفة البيع المستهدفة</span><Decision :decision="r.decision" full /></div>
                    <details class="border-t border-line pt-2">
                        <summary class="font-semibold text-brand">باقي التفاصيل</summary>
                        <template v-for="g in more" :key="g.label">
                            <h3 class="font-semibold mt-3">{{ g.label }}</h3>
                            <dl class="grid grid-cols-3 gap-x-3 gap-y-2 mt-1">
                                <div v-for="c in g.items" :key="c.key" :title="c.hint" class="px-1.5"><dt class="text-xs text-soft">{{ c.label }}</dt><dd class="font-bold"><span :class="!g.rank && 'num'">{{ c.fmt(r[c.key]) }}</span></dd></div>
                            </dl>
                        </template>
                        <h3 class="font-semibold mt-3">{{ r.ads.length > 1 ? `مستخدم في ${r.ads.length} إعلانات` : 'الإعلان' }}</h3>
                        <ul class="mt-1 space-y-1.5"><li v-for="a in r.ads" :key="a.id">
                            <Link :href="detail(a.id)" class="text-brand font-semibold hover:underline">{{ a.name || a.id }}</Link>
                            <span class="block text-xs text-soft">{{ [a.campaign, a.adset].filter(Boolean).join(' / ') }}</span>
                            <span class="block text-xs text-soft">صرف <span class="num">{{ dec(a.spend) }}</span><template v-if="salesOn">، أوردرات <span class="num">{{ int(a.orders) }}</span></template></span>
                        </li></ul>
                    </details>
                </div>
            </li>
        </ul>
        <p class="text-soft">كل المبالغ بـ {{ cur }}. <template v-if="salesOn">الربح = اللي اتحصّل في الشيت − صرف الإعلان، من غير أي مصاريف تانية. </template>مشاهدات 15 ث يعني اتفرج 15 ثانية، أو كمّل الفيديو لو أقصر.</p>
        <AdDialog v-if="viewing" :ad="viewing" :formats="formats" :since="filters.since" :until="filters.until" @close="viewing = null" />
    </div>
</template>
