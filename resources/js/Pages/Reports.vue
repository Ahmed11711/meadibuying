<script setup>
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import DateRange from '../Components/DateRange.vue';
import DayBars from '../Components/DayBars.vue';
import Decision from '../Components/Decision.vue';
import Notice from '../Components/Notice.vue';
import { allColumns, toCsv } from '../columns';
import { currency, day, dec, int, pct } from '../format';
const props = defineProps({ filters: Object, account: Object, presets: Array, report: Object });
const tz = usePage().props.timezone;
const cur = computed(() => currency(props.account?.currency));
const r = computed(() => props.report), t = computed(() => r.value.totals), old = computed(() => r.value.previous.totals);
const change = (x) => router.get('/reports', x, { preserveState: true, preserveScroll: true });
const isOn = (p) => p.since === props.filters.since && p.until === props.filters.until;
const name = computed(() => props.presets.find(isOn)?.label);
const span = (a, b) => (a === b ? day(a) : `من ${day(a)} لـ ${day(b)}`);
const range = computed(() => `since=${props.filters.since}&until=${props.filters.until}`);
let timer;
onMounted(() => (timer = setInterval(() => r.value.period.pending && !document.hidden && router.reload({ only: ['report'] }), 5000)));
onBeforeUnmount(() => clearInterval(timer));

// good: الاتجاه الأحسن. الصرف مالوش اتجاه أحسن.
const kpis = computed(() => [
    ['الصرف', 'spend', dec, null, cur.value], ['كلمونا', 'conversations', int, 1], ['اشتركوا', 'orders', int, 1], ['الإيراد', 'collected', dec, 1, cur.value],
    ['تكلفة المحادثة', 'cost_per_conversation', dec, -1, cur.value], ['تكلفة الاشتراك', 'cost_per_order', dec, -1, cur.value], ['نسبة الإغلاق', 'close_rate', pct, 1], ['ROAS', 'roas', dec, 1],
].map(([label, key, fmt, good, unit]) => {
    const now = t.value[key], was = old.value?.[key];
    const diff = now != null && was ? ((now - was) / was) * 100 : null;
    return { label, unit, value: fmt(now), was: was != null ? fmt(was) : null, diff: diff == null ? null : `${diff > 0 ? '+' : ''}${Math.round(diff)}%`, tone: !good || !diff ? 'text-soft' : diff * good > 0 ? 'text-good' : 'text-bad' };
}));
const outside = computed(() => ({ orders: r.value.sheet.orders - t.value.orders, collected: r.value.sheet.collected - t.value.collected }));
const maxOrders = computed(() => Math.max(1, ...r.value.ads.map((a) => a.orders)));
const best = computed(() => r.value.highlights);
const series = (k) => r.value.daily.map((d) => ({ date: d.date, value: d[k] }));
const print = () => window.print();
const exportCsv = () => {
    const keys = ['spend', 'conversations', 'orders', 'not_bought', 'close_rate', 'cost_per_conversation', 'cost_per_order', 'collected', 'roas', 'decision'];
    const all = allColumns(tz);
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([toCsv(r.value.ads, keys.map((k) => all.find((c) => c.key === k)))], { type: 'text/csv;charset=utf-8' }));
    a.download = `report-${props.filters.since}-${props.filters.until}.csv`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
};
</script>
<template>
    <Head title="التقارير" />
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <div class="me-auto"><h1 class="text-xl font-bold">{{ name ? `تقرير ${name}` : 'تقرير الفترة' }}</h1><p class="text-soft">{{ span(filters.since, filters.until) }}<template v-if="account?.name">، {{ account.name }}</template></p></div>
            <div class="flex gap-2 print:hidden"><button class="btn" @click="exportCsv">تصدير CSV</button><button class="btn btn-main" @click="print">اطبع أو احفظ PDF</button></div>
        </div>
        <div class="flex flex-wrap items-center gap-2 print:hidden">
            <button v-for="p in presets" :key="p.label" class="btn" :class="isOn(p) && '!bg-tint !border-brand text-brand-deep'" :aria-pressed="isOn(p)" @click="change({ since: p.since, until: p.until })">{{ p.label }}</button>
            <DateRange class="sm:ms-auto" v-bind="{ since: filters.since, until: filters.until, today: filters.today }" @change="change" />
        </div>
        <Notice v-if="!report.has_sales" kind="warn">شيت المبيعات لسه متقراش، فالاشتراكات والإيراد مش ظاهرين. <Link href="/settings" class="font-bold underline">اربط الشيت</Link></Notice>

        <section>
            <dl class="card grid grid-cols-2 md:grid-cols-4 gap-px bg-line overflow-hidden">
                <div v-for="k in kpis" :key="k.label" class="bg-card px-4 py-3">
                    <dt class="text-soft">{{ k.label }}</dt>
                    <dd class="text-xl font-bold"><span class="num">{{ k.value }}</span> <span v-if="k.unit" class="text-xs font-normal text-soft">{{ k.unit }}</span></dd>
                    <dd v-if="k.was !== null" class="text-xs text-soft"><b v-if="k.diff" class="num" :class="k.tone">{{ k.diff }}</b> كان <span class="num">{{ k.was }}</span></dd>
                </div>
            </dl>
            <p class="text-soft mt-2"><template v-if="old">المقارنة بالفترة {{ span(report.previous.since, report.previous.until) }}.</template><template v-else>مفيش مقارنة، لأن بيانات الفترة {{ span(report.previous.since, report.previous.until) }} مش متسجلة كلها.</template> الأرقام دي للأوردرات المربوطة بإعلانات بس.</p>
        </section>

        <div class="grid lg:grid-cols-2 gap-4 items-start">
            <section class="card p-4">
                <h2 class="font-bold text-base mb-2">أهم اللي حصل</h2>
                <ul class="space-y-2">
                    <li v-if="best.best">أرخص اشتراك من <Link :href="`/items/${best.best.id}?${range}`" class="font-bold text-brand">{{ best.best.name }}</Link>: {{ int(best.best.orders) }} اشتراك، الواحد بـ {{ dec(best.best.cost_per_order) }} {{ cur }}.</li>
                    <li v-if="best.most">أكتر إعلان جاب رسايل <Link :href="`/items/${best.most.id}?${range}`" class="font-bold text-brand">{{ best.most.name }}</Link>: {{ int(best.most.conversations) }} كلمونا، و{{ int(best.most.orders) }} اشتركوا.</li>
                    <li v-if="best.waste">أكتر صرف من غير اشتراك <Link :href="`/items/${best.waste.id}?${range}`" class="font-bold text-bad">{{ best.waste.name }}</Link>: {{ dec(best.waste.spend) }} {{ cur }}.</li>
                    <li v-if="!best.best && !best.most && !best.waste" class="text-soft">مفيش بيانات كفاية في الفترة دي.</li>
                </ul>
            </section>
            <section class="card p-4">
                <h2 class="font-bold text-base mb-2">كل مبيعات الشيت</h2>
                <dl class="grid grid-cols-[1fr_auto_auto] gap-x-6 gap-y-1">
                    <dt>إجمالي الاشتراكات</dt><dd><b class="num">{{ int(report.sheet.orders) }}</b></dd><dd><b class="num">{{ dec(report.sheet.collected) }}</b></dd>
                    <dt class="text-soft">منها تقسيط جديد</dt><dd><span class="num">{{ int(report.sheet.installments) }}</span></dd><dd><span class="num">{{ dec(report.sheet.installments_money) }}</span></dd>
                    <dt class="text-soft">تكملة أقساط (مش اشتراك جديد)</dt><dd><span class="num">{{ int(report.sheet.completions) }}</span></dd><dd><span class="num">{{ dec(report.sheet.completions_money) }}</span></dd>
                    <dt class="text-soft">مش مربوط بإعلان</dt><dd><span class="num">{{ int(outside.orders) }}</span></dd><dd><span class="num">{{ dec(outside.collected) }}</span></dd>
                </dl>
                <Link v-if="outside.orders > 0" :href="`/sales?${range}`" class="inline-block mt-2 font-semibold text-brand hover:underline print:hidden">شوف اللي مش مربوط</Link>
            </section>
        </div>

        <section class="card overflow-hidden">
            <h2 class="font-bold text-base p-3 border-b border-line">كل إعلان: كام كلمنا وكام اشترك</h2>
            <div class="overflow-x-auto"><table class="w-full">
                <thead><tr class="bg-page"><th class="c">الإعلان</th><th class="c">الصرف</th><th class="c">كلمونا</th><th class="c w-1/6 min-w-28">اشتركوا</th><th class="c">كلمونا ولم يشتركوا (تقريبي)</th><th class="c">نسبة الإغلاق</th><th class="c">تكلفة الاشتراك</th><th class="c">الإيراد</th><th class="c">ROAS</th><th class="c">القرار</th></tr></thead>
                <tbody>
                    <tr v-for="a in report.ads" :key="a.id"><td class="c"><Link :href="`/items/${a.id}?${range}`" class="font-bold text-brand hover:underline">{{ a.name }}</Link><span class="block text-xs text-soft">{{ a.campaign?.name }}</span></td>
                        <td class="c"><span class="num">{{ dec(a.spend) }}</span></td><td class="c"><span class="num">{{ int(a.conversations) }}</span></td>
                        <td class="c"><b class="num">{{ int(a.orders) }}</b><span class="block h-1.5 mt-1 rounded-e bg-brand" :style="{ width: `${(a.orders / maxOrders) * 100}%` }"></span></td>
                        <td class="c"><span class="num">{{ int(a.not_bought) }}</span></td><td class="c"><span class="num">{{ pct(a.close_rate) }}</span></td><td class="c"><span class="num">{{ dec(a.cost_per_order) }}</span></td><td class="c"><span class="num">{{ dec(a.collected) }}</span></td><td class="c"><span class="num">{{ dec(a.roas) }}</span></td><td class="c"><Decision :decision="a.decision" /></td></tr>
                    <tr v-if="!report.ads.length"><td class="c text-soft" colspan="10">مفيش إعلانات صرفت في الفترة دي.</td></tr>
                </tbody>
                <tfoot v-if="report.ads.length"><tr class="bg-page font-bold"><td class="c">الإجمالي</td><td v-for="[k, f] in [['spend', dec], ['conversations', int], ['orders', int], ['not_bought', int], ['close_rate', pct], ['cost_per_order', dec], ['collected', dec], ['roas', dec]]" :key="k" class="c"><span class="num">{{ f(t[k]) }}</span></td><td class="c"></td></tr></tfoot>
            </table></div>
        </section>

        <section class="card p-4 grid md:grid-cols-3 gap-6 break-inside-avoid">
            <DayBars title="الصرف كل يوم" :unit="cur" :points="series('spend')" :format="dec" />
            <DayBars title="كلمونا كل يوم" :points="series('conversations')" :format="int" />
            <DayBars title="اشتراكات الشيت كل يوم" :points="series('orders')" :format="int" />
        </section>

        <section class="card overflow-hidden">
            <h2 class="font-bold text-base p-3 border-b border-line">الحملات</h2>
            <div class="overflow-x-auto"><table class="w-full">
                <thead><tr class="bg-page"><th class="c">الحملة</th><th class="c">الصرف</th><th class="c">كلمونا</th><th class="c">اشتركوا</th><th class="c">تكلفة الاشتراك</th><th class="c">الإيراد</th><th class="c">ROAS</th></tr></thead>
                <tbody><tr v-for="c in report.campaigns" :key="c.id"><td class="c font-semibold">{{ c.name }}</td><td class="c"><span class="num">{{ dec(c.spend) }}</span></td><td class="c"><span class="num">{{ int(c.conversations) }}</span></td><td class="c"><span class="num">{{ int(c.orders) }}</span></td><td class="c"><span class="num">{{ dec(c.cost_per_order) }}</span></td><td class="c"><span class="num">{{ dec(c.collected) }}</span></td><td class="c"><span class="num">{{ dec(c.roas) }}</span></td></tr></tbody>
            </table></div>
        </section>

        <div class="grid lg:grid-cols-2 gap-4 items-start">
            <section v-for="[title, rows] in [['المودريتور', report.moderators], ['الكورسات', report.courses]]" :key="title" class="card overflow-hidden">
                <h2 class="font-bold text-base p-3 border-b border-line">{{ title }}</h2>
                <div class="overflow-x-auto"><table class="w-full">
                    <thead><tr class="bg-page"><th class="c">الاسم</th><th class="c">اشتراكات</th><th class="c">تكملة أقساط</th><th class="c">المحصل</th></tr></thead>
                    <tbody><tr v-for="m in rows" :key="m.name"><td class="c font-semibold">{{ m.name ?? 'مش مكتوب' }}</td><td class="c"><span class="num">{{ int(m.orders) }}</span></td><td class="c"><span class="num">{{ int(m.completions) }}</span></td><td class="c"><span class="num">{{ dec(m.collected) }}</span></td></tr>
                        <tr v-if="!rows.length"><td class="c text-soft" colspan="4">مفيش مبيعات في الفترة دي.</td></tr></tbody>
                </table></div>
            </section>
        </div>
    </div>
</template>
<style scoped>
@reference "../../css/app.css";
.c { @apply text-start px-3 py-2 border-b border-line; }
</style>
