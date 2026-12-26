<script setup>
import { computed } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import DateRange from '../Components/DateRange.vue';
import Notice from '../Components/Notice.vue';
import { DASH, day, dec, int, pct } from '../format';
const props = defineProps({ filters: Object, report: Object });
const page = usePage();
const change = (r) => router.get('/team', r, { preserveState: true, preserveScroll: true });
const withInstallments = computed(() => props.report.course_prices.filter((c) => c.has_installments));
const form = useForm({ prices: Object.fromEntries(props.report.course_prices.map((c) => [c.key, c.price ?? ''])) });
const tables = computed(() => [['المودريتور', props.report.moderators], ['الكورس', props.report.courses]]);
</script>
<template>
    <Head title="الأداء والأقساط" />
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-xl font-bold me-auto">الأداء والأقساط</h1>
            <DateRange v-bind="{ since: filters.since, until: filters.until, today: filters.today }" @change="change" />
        </div>
        <Notice v-if="page.props.flash" :kind="page.props.flash.ok ? 'ok' : 'bad'">{{ page.props.flash.text }}</Notice>
        <section v-for="[title, rows] in tables" :key="title" class="card overflow-hidden">
            <h2 class="font-bold text-base p-3 border-b border-line">أداء {{ title }}</h2>
            <div class="overflow-x-auto"><table class="w-full">
                <thead><tr class="bg-page"><th class="c">{{ title }}</th><th class="c w-1/4 min-w-36">أوردرات</th><th class="c">من الإجمالي</th><th class="c">منها تقسيط</th><th class="c">تكملة أقساط</th><th class="c">المحصل</th><th class="c">المحصل لكل أوردر</th></tr></thead>
                <tbody><tr v-for="r in rows" :key="r.name"><td class="c font-semibold">{{ r.name ?? 'مش مكتوب' }}</td>
                    <td class="c"><span class="num">{{ int(r.orders) }}</span><span class="block h-1.5 mt-1 rounded-e bg-brand" :style="{ width: `${r.share}%` }"></span></td>
                    <td class="c"><span class="num">{{ pct(r.share) }}</span></td><td class="c"><span class="num">{{ int(r.installments) }}</span></td><td class="c"><span class="num">{{ int(r.completions) }}</span></td><td class="c"><span class="num">{{ dec(r.collected) }}</span></td><td class="c"><span class="num">{{ dec(r.average) }}</span></td></tr>
                    <tr v-if="!rows.length"><td class="c text-soft" colspan="7">مفيش مبيعات في الفترة دي.</td></tr></tbody>
            </table></div>
        </section>
        <section class="card overflow-hidden">
            <div class="p-4 border-b border-line space-y-3">
                <h2 class="font-bold text-base">الأقساط المتبقية</h2>
                <p class="text-soft">سعر الكورس − كل اللي العميل دفعه فيه، من كل الشيت مش من الفترة بس.</p>
                <form v-if="withInstallments.length" class="flex flex-wrap items-end gap-3" @submit.prevent="form.post('/team/prices', { preserveScroll: true, preserveState: true })">
                    <div v-for="c in withInstallments" :key="c.key"><label class="label" :for="c.key">سعر {{ c.name }}</label>
                        <input :id="c.key" v-model="form.prices[c.key]" type="number" min="0" step="any" class="field !w-44 !h-9" :placeholder="c.suggested ? `غالباً ${int(c.suggested)}` : ''" /></div>
                    <button class="btn btn-main" :disabled="form.processing">احفظ الأسعار</button>
                </form>
                <Notice v-if="report.remaining.unknown" kind="warn">فيه {{ report.remaining.unknown }} عميل تقسيط مش محسوبين، لأن سعر الكورس بتاعهم مش محدد.</Notice>
                <p v-if="report.remaining.rows.length" class="text-base">المتبقي: <b class="num">{{ dec(report.remaining.total) }}</b> ج.م على {{ report.remaining.rows.length }} عميل</p>
            </div>
            <div v-if="report.remaining.rows.length" class="overflow-x-auto max-h-[60vh]"><table class="w-full">
                <thead><tr class="bg-page"><th class="c">العميل</th><th class="c">التليفون</th><th class="c">الكورس</th><th class="c">دفع</th><th class="c">المتبقي</th><th class="c">آخر دفعة</th><th class="c">المودريتور</th></tr></thead>
                <tbody><tr v-for="(r, i) in report.remaining.rows" :key="i"><td class="c">{{ r.name ?? DASH }}</td><td class="c"><span class="num">{{ r.phone }}</span></td><td class="c">{{ r.course }}</td><td class="c"><span class="num">{{ dec(r.paid) }}</span></td><td class="c font-bold"><span class="num">{{ dec(r.remaining) }}</span></td><td class="c">{{ r.last ? day(r.last) : DASH }}</td><td class="c">{{ r.moderator ?? DASH }}</td></tr></tbody>
            </table></div>
            <p v-else class="p-4 text-soft">{{ report.remaining.unknown ? 'حدد أسعار الكورسات فوق عشان المتبقي يظهر.' : 'مفيش أقساط متبقية.' }}</p>
        </section>
    </div>
</template>
<style scoped>
@reference "../../css/app.css";
.c { @apply text-start px-3 py-2 border-b border-line; }
</style>
