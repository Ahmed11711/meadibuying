<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import DateRange from '../Components/DateRange.vue';
import Notice from '../Components/Notice.vue';
import { DASH, STATUS, day, dec, int, time } from '../format';

const props = defineProps({ filters: Object, ready: Boolean, report: Object, sync: Object });
const page = usePage();
const tz = page.props.timezone;
const change = (r) => router.get('/sales', r, { preserveState: true, preserveScroll: true });

const loading = ref(false);
const refresh = () => router.post('/sales/refresh', {}, { preserveScroll: true, preserveState: true, onStart: () => (loading.value = true), onFinish: () => (loading.value = false) });

const t = computed(() => props.report.totals);
const has = computed(() => props.sync.last_success);
const kpis = computed(() => [
    ['أوردرات جديدة', int(t.value.orders)], ['إجمالي المحصل', dec(t.value.collected), 'ج.م'],
    ['منها تقسيط', `${int(t.value.installments)}`, `بـ ${dec(t.value.installments_money)} ج.م`],
    ['تكملة أقساط', int(t.value.completions), `بـ ${dec(t.value.completions_money)} ج.م`],
]);

const tab = ref('codes');
const tabs = computed(() => [
    ['codes', 'الأكواد والإعلانات', props.report.needs_link], ['no_code', 'من غير كود', props.report.no_code.count],
    ['incomplete', 'صفوف ناقصة', props.report.incomplete.count], ['duplicates', 'تكرارات', props.report.duplicates.count], ['payments', 'حالات الدفع', 0],
]);
const list = computed(() => props.report[tab.value]);
const TYPE = { full: 'بيع كامل', installment: 'تقسيط (بيع جديد)', installment_payment: 'تكملة قسط (فلوس بس)', missing: 'ناقصة' };
const MATCH = { auto: ['متطابق', 'text-good'], manual: ['ربط يدوي', 'text-good'], ignored: ['مش إعلان', 'text-soft'], ambiguous: ['أكتر من إعلان بنفس الكود', 'text-warn'], none: ['محتاج ربط', 'text-bad'] };

const editing = ref(null), choice = ref(''), q = ref('');
const edit = (c) => { editing.value = c.key; choice.value = c.ad?.id ?? c.candidates[0]?.id ?? ''; q.value = ''; };
const options = computed(() => {
    const c = props.report.codes.find((c) => c.key === editing.value);
    if (!c) return [];
    const first = c.candidates.map((a) => a.id), s = q.value.trim().toLowerCase();
    const match = props.report.ads.filter((a) => !s || `${a.name} ${a.campaign} ${a.adset}`.toLowerCase().includes(s));
    return [...match.filter((a) => first.includes(a.id)), ...match.filter((a) => !first.includes(a.id))].slice(0, 200);
});
const save = (key, action) => router.post('/sales/link', { key, action, ad_id: choice.value }, { preserveScroll: true, preserveState: true, onSuccess: () => (editing.value = null) });
const label = (a) => `${a.name}، ${a.adset}، ${a.campaign} (${STATUS[a.status]?.[0] ?? 'غير معروف'})`;
</script>

<template>
    <Head title="المبيعات" />
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <div class="me-auto">
                <h1 class="text-xl font-bold">المبيعات من الشيت</h1>
                <p class="text-soft">آخر قراءة للشيت: {{ has ? time(sync.last_success, tz) : 'لسه محصلتش' }}. بيتقري لوحده كل 10 دقايق.</p>
            </div>
            <DateRange v-bind="{ since: filters.since, until: filters.until, today: filters.today }" @change="change" />
            <button class="btn btn-main" :disabled="loading || !ready" @click="refresh">{{ loading ? 'بنقرا الشيت…' : 'حدّث' }}</button>
        </div>

        <Notice v-if="page.props.flash" :kind="page.props.flash.ok ? 'ok' : 'bad'">{{ page.props.flash.text }}</Notice>
        <Notice v-else-if="sync.error" kind="bad">آخر قراءة للشيت فشلت، والأرقام دي من آخر قراءة ناجحة: {{ sync.error }}</Notice>

        <div v-if="!ready && !has" class="card p-8 max-w-xl">
            <h2 class="text-base font-bold mb-2">اربط شيت المبيعات</h2>
            <p class="text-soft mb-4">ارفع ملف Service Account، وحط رابط الشيت، واختار التابات والأعمدة.</p>
            <Link href="/settings" class="btn btn-main">افتح الإعدادات</Link>
        </div>

        <template v-else>
            <dl class="card grid grid-cols-2 lg:grid-cols-4 gap-px bg-line overflow-hidden">
                <div v-for="[l, v, sub] in kpis" :key="l" class="bg-card px-4 py-3"><dt class="text-soft">{{ l }}</dt><dd class="text-lg font-bold"><span class="num">{{ v }}</span> <span v-if="sub" class="text-xs font-medium text-soft">{{ sub }}</span></dd></div>
            </dl>

            <section class="card overflow-hidden">
                <div class="flex flex-wrap gap-2 p-3 border-b border-line" role="group" aria-label="القايمة">
                    <button v-for="[id, l, n] in tabs" :key="id" class="btn" :class="tab === id && '!bg-tint !border-brand text-brand-deep'" :aria-pressed="tab === id" @click="tab = id">
                        {{ l }} <span v-if="n" class="rounded-full bg-warn-tint text-warn px-2 text-xs num">{{ n }}</span>
                    </button>
                </div>

                <div v-if="tab === 'codes'" class="overflow-x-auto">
                    <table class="w-full">
                        <thead><tr class="bg-page"><th class="c">الكود</th><th class="c">الإعلان</th><th class="c">الحالة</th><th class="c">أوردرات</th><th class="c">منها تقسيط</th><th class="c">المحصل</th><th class="c"></th></tr></thead>
                        <tbody>
                            <template v-for="c in report.codes" :key="c.key">
                                <tr>
                                    <td class="c font-semibold">{{ c.source }}<span v-if="c.key !== c.source" class="block text-xs text-soft">{{ c.key }}</span></td>
                                    <td class="c"><Link v-if="c.ad" :href="`/items/${c.ad.id}?since=${filters.since}&until=${filters.until}`" class="text-brand font-semibold hover:underline">{{ c.ad.name }}</Link><template v-else>{{ DASH }}</template>
                                        <span v-if="c.ad" class="block text-xs text-soft">{{ c.ad.campaign }}</span></td>
                                    <td class="c font-medium" :class="MATCH[c.status][1]">{{ MATCH[c.status][0] }}</td>
                                    <td class="c"><span class="num">{{ int(c.orders) }}</span></td><td class="c"><span class="num">{{ int(c.installments) }}</span></td><td class="c"><span class="num">{{ dec(c.collected) }}</span></td>
                                    <td class="c"><button class="btn !h-8" @click="editing === c.key ? (editing = null) : edit(c)">{{ c.status === 'none' || c.status === 'ambiguous' ? 'اربط' : 'عدّل' }}</button></td>
                                </tr>
                                <tr v-if="editing === c.key"><td colspan="7" class="c bg-tint">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <input v-model="q" type="search" class="field !w-52 !h-9" placeholder="ابحث عن إعلان" aria-label="ابحث عن إعلان" />
                                        <select v-model="choice" class="field !w-auto !h-9 max-w-full" aria-label="الإعلان"><option value="" disabled>اختار الإعلان</option><option v-for="a in options" :key="a.id" :value="a.id">{{ label(a) }}</option></select>
                                        <button class="btn btn-main" :disabled="!choice" @click="save(c.key, 'link')">احفظ الربط</button>
                                        <button class="btn" @click="save(c.key, 'ignore')">ده مش إعلان</button>
                                        <button v-if="c.status === 'manual' || c.status === 'ignored'" class="btn" @click="save(c.key, 'clear')">رجّع المطابقة التلقائية</button>
                                    </div>
                                    <p v-if="c.candidates.length && c.status === 'none'" class="mt-2 text-soft">فيه إعلان كوده قريب، والفرق في الأصفار بس. راجعه قبل ما تحفظ.</p>
                                </td></tr>
                            </template>
                            <tr v-if="!report.codes.length"><td colspan="7" class="c text-soft">مفيش أوردرات بكود في الفترة دي.</td></tr>
                        </tbody>
                    </table>
                </div>

                <div v-else-if="tab === 'payments'" class="overflow-x-auto">
                    <p class="p-3 text-soft">دي كل القيم المكتوبة في عمود حالة الدفع، وإزاي اتحسبت. تكملة القسط بتدخل في المحصل ومش بتتعد أوردر جديد.</p>
                    <table class="w-full"><thead><tr class="bg-page"><th class="c">المكتوب في الشيت</th><th class="c">بتتحسب</th><th class="c">عدد الصفوف</th></tr></thead>
                        <tbody><tr v-for="p in report.payments" :key="p.payment"><td class="c font-semibold">{{ p.payment }}</td><td class="c">{{ TYPE[p.payment_type] }}</td><td class="c"><span class="num">{{ int(p.n) }}</span></td></tr></tbody></table>
                </div>

                <div v-else class="overflow-x-auto">
                    <p v-if="tab === 'duplicates'" class="p-3 text-soft">نفس الرقم اشترى نفس الكورس أكتر من مرة. التكرارات لسه محسوبة في الأرقام لحد ما تتصلح في الشيت.</p>
                    <p v-if="tab === 'incomplete'" class="p-3 text-soft">صف من غير تاريخ مش بيدخل في أي فترة، وصف من غير حالة دفع مش بيتعد أوردر.</p>
                    <table class="w-full">
                        <thead><tr class="bg-page"><th class="c">الصف</th><th class="c">التاريخ</th><th class="c">العميل</th><th class="c">التليفون</th><th class="c">الكورس</th><th class="c">السعر</th><th class="c">حالة الدفع</th><th class="c">المصدر</th><th class="c">المودريتور</th><th v-if="tab !== 'no_code'" class="c">الملاحظة</th></tr></thead>
                        <tbody>
                            <tr v-for="r in list.rows" :key="r.id">
                                <td class="c whitespace-nowrap"><span class="num">{{ r.row_number }}</span><span class="block text-xs text-soft">{{ r.tab }}</span></td>
                                <td class="c whitespace-nowrap">{{ r.date ? day(r.date) : DASH }}</td><td class="c">{{ r.name ?? DASH }}</td><td class="c"><span class="num">{{ r.phone ?? DASH }}</span></td><td class="c">{{ r.course ?? DASH }}</td>
                                <td class="c"><span class="num">{{ dec(r.price) }}</span></td><td class="c">{{ r.payment ?? DASH }}</td><td class="c">{{ r.source ?? DASH }}</td><td class="c">{{ r.moderator ?? DASH }}</td>
                                <td v-if="tab === 'incomplete'" class="c text-bad font-medium">{{ r.issues.join('، ') }}</td><td v-if="tab === 'duplicates'" class="c text-warn font-medium">مكرر مع صف {{ r.duplicate_of }}</td>
                            </tr>
                            <tr v-if="!list.rows.length"><td colspan="10" class="c text-soft">مفيش صفوف هنا في الفترة دي.</td></tr>
                        </tbody>
                    </table>
                    <p v-if="list.count > list.rows.length" class="p-3 text-soft">ظاهر أحدث {{ list.rows.length }} من {{ list.count }}. قلّل الفترة عشان تشوف الباقي.</p>
                </div>
            </section>
        </template>
    </div>
</template>

<style scoped>
@reference "../../css/app.css";
.c { @apply text-start px-3 py-2 border-b border-line; }
</style>
