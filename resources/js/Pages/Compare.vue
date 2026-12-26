<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AdDialog from '../Components/AdDialog.vue';
import DateRange from '../Components/DateRange.vue';
import Decision from '../Components/Decision.vue';
import Explain from '../Components/Explain.vue';
import StatusBadge from '../Components/StatusBadge.vue';
import TagEditor from '../Components/TagEditor.vue';
import Thumb from '../Components/Thumb.vue';
import { allColumns, value } from '../columns';
const props = defineProps({ filters: Object, account: Object, report: Object, formats: Array, tagOptions: Object });
const cols = allColumns(usePage().props.timezone).filter((c) => c.fmt && !c.text);
const ads = computed(() => props.report.rows);
const viewing = ref(null);
const go = (r) => router.get('/compare', { ids: props.filters.ids.join(','), since: props.filters.since, until: props.filters.until, ...r }, { preserveState: true, preserveScroll: true });
const remove = (id) => go({ ids: props.filters.ids.filter((i) => i !== id).join(',') });
// الأفضل بيتعلم بس لو فيه فرق فعلي
const isBest = (c, r) => {
    if (!c.best) return false;
    const v = ads.value.map((a) => value(c, a)).filter((x) => x != null);
    if (v.length < 2 || Math.min(...v) === Math.max(...v)) return false;
    return value(c, r) === (c.best === 'high' ? Math.max(...v) : Math.min(...v));
};
let timer;
onMounted(() => (timer = setInterval(() => props.report.period.pending && !document.hidden && router.reload({ only: ['report'] }), 5000)));
onBeforeUnmount(() => clearInterval(timer));
</script>
<template>
    <Head title="مقارنة الإعلانات" />
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <div class="me-auto"><h1 class="text-xl font-bold">مقارنة الإعلانات</h1><Link :href="`/?level=ad&since=${filters.since}&until=${filters.until}`" class="text-brand font-semibold hover:underline">رجوع للإعلانات</Link></div>
            <DateRange v-bind="{ since: filters.since, until: filters.until, today: filters.today }" @change="go" />
        </div>
        <p v-if="ads.length < 2" class="card p-6 text-soft">علّم على إعلانين أو أكتر من جدول الإعلانات واضغط "قارن".</p>
        <div v-if="ads.length" class="card overflow-x-auto">
            <table class="w-full">
                <thead><tr><th class="c sticky start-0 bg-card min-w-32"><span class="sr-only">المؤشر</span></th>
                    <th v-for="a in ads" :key="a.id" class="c align-top min-w-64 font-normal">
                        <button class="block" :aria-label="`شوف الإعلان ${a.name}`" @click="viewing = a"><Thumb :src="a.thumb" :video="a.is_video" class="size-36" /></button>
                        <Link :href="`/items/${a.id}?since=${filters.since}&until=${filters.until}`" class="block mt-2 font-bold text-brand hover:underline">{{ a.name }}</Link>
                        <div class="flex items-center gap-3 my-1"><StatusBadge :status="a.status" /><button class="text-soft text-xs hover:underline" @click="remove(a.id)">شيله</button></div>
                        <TagEditor :ad-id="a.id" :tags="a.tags" :options="tagOptions" class="mt-3" />
                    </th></tr></thead>
                <tbody>
                    <tr><th scope="row" class="c sticky start-0 bg-card font-semibold">القرار المقترح</th><td v-for="a in ads" :key="a.id" class="c"><Decision :decision="a.decision" full /></td></tr>
                    <tr><th scope="row" class="c sticky start-0 bg-card font-semibold">السبب المتوقع</th><td v-for="a in ads" :key="a.id" class="c align-top"><Explain :ad-id="a.id" :since="filters.since" :until="filters.until" :against="filters.ids" /></td></tr>
                    <tr v-for="c in cols" :key="c.key"><th scope="row" class="c sticky start-0 bg-card font-semibold" :title="c.hint">{{ c.label }}</th>
                        <td v-for="a in ads" :key="a.id" class="c" :class="isBest(c, a) && 'bg-tint'"><span class="num" :class="isBest(c, a) && 'font-bold text-good'">{{ c.fmt(value(c, a)) }}</span><span v-if="isBest(c, a)" class="text-xs text-good ms-2">الأفضل</span></td></tr>
                </tbody>
            </table>
        </div>
        <AdDialog v-if="viewing" :ad="viewing" :formats="formats" :since="filters.since" :until="filters.until" :against="filters.ids" @close="viewing = null" />
    </div>
</template>
<style scoped>
@reference "../../css/app.css";
.c { @apply text-start px-3 py-2 border-b border-line; }
</style>
