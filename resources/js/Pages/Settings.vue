<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import Notice from '../Components/Notice.vue';
import { date, time } from '../format';

const props = defineProps({ settings: Object, rules: Object });
const page = usePage();
const tz = page.props.timezone;
const flash = (s) => (page.props.flash?.section === s ? page.props.flash : null);
const m = computed(() => props.settings.meta), g = computed(() => props.settings.google);

const meta = useForm({ meta_token: '', meta_account_id: m.value.account_id ?? '', meta_api_version: m.value.api_version });
const saveMeta = () => meta.post('/settings/meta', { preserveScroll: true, onSuccess: () => meta.reset('meta_token') });

const fileInput = ref(null);
const google = useForm({ key_file: null, sheet_url: g.value.sheet_url ?? '' });
const saveGoogle = () => google.post('/settings/google', { preserveScroll: true, onSuccess: () => { google.key_file = null; if (fileInput.value) fileInput.value.value = ''; if (page.props.flash?.ok) loadTabs(); } });

const busy = ref(null);
const act = (method, url, name) => router[method](url, method === 'delete' ? { preserveScroll: true, onStart: () => (busy.value = name), onFinish: () => (busy.value = null) } : {}, method === 'delete' ? undefined : { preserveScroll: true, onStart: () => (busy.value = name), onFinish: () => (busy.value = null) });
const remove = (url, what) => window.confirm(`تمسح ${what} من السيرفر؟`) && act('delete', url, url);

const SALES = { date: ['التاريخ', ['تاريخ', 'date']], name: ['اسم العميل', ['اسم', 'name']], phone: ['رقم التليفون', ['تليفون', 'موبايل', 'رقم', 'phone']], course: ['الكورس', ['كورس', 'course']], price: ['السعر', ['سعر', 'مبلغ', 'price']], payment: ['حالة الدفع', ['دفع', 'حالة', 'payment']], source: ['المصدر (كود الإعلان)', ['مصدر', 'كود', 'source']], moderator: ['المودريتور', ['مودريتور', 'moderator']] };
const CODES = { code: ['كود الإعلان', ['كود', 'code']], campaign: ['الحملة', ['حملة', 'campaign']], adset: ['المجموعة', ['مجموعة', 'ad set', 'adset']] };
const map = useForm({ sales_tabs: [...g.value.sales_tabs], codes_tab: g.value.codes_tab ?? '', header_row: g.value.header_row, sales_columns: { ...g.value.sales_columns }, codes_columns: { ...g.value.codes_columns } });
const tabs = ref([...new Set([...g.value.sales_tabs, g.value.codes_tab].filter(Boolean))]);
const headers = reactive({ sales: [], codes: [] });
const mapError = ref('');

const info = async (q) => {
    const r = await fetch(`/settings/google/info?${new URLSearchParams(q)}`, { headers: { Accept: 'application/json' } });
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.message || 'حصل خطأ. جرب تاني.');
    return j;
};
const run = async (fn) => { mapError.value = ''; busy.value = 'map'; try { await fn(); } catch (e) { mapError.value = e.message; } busy.value = null; };
const loadTabs = () => run(async () => { tabs.value = (await info({})).tabs; await loadHeaders(); });
// بيقترح العمود المناسب من اسمه، والمستخدم يقدر يغيره.
const guess = (spec, target, list) => {
    for (const [k, [, words]] of Object.entries(spec)) {
        if (list.includes(target[k])) continue;
        const taken = Object.values(target);
        target[k] = list.find((h) => !taken.includes(h) && words.some((w) => h.toLowerCase().includes(w))) ?? '';
    }
};
const loadHeaders = async () => {
    if (map.sales_tabs[0]) { headers.sales = (await info({ tab: map.sales_tabs[0], row: map.header_row })).headers; guess(SALES, map.sales_columns, headers.sales); }
    if (map.codes_tab) { headers.codes = (await info({ tab: map.codes_tab, row: map.header_row })).headers; guess(CODES, map.codes_columns, headers.codes); }
};
onMounted(() => { if (g.value.client_email && g.value.sheet_url && g.value.tested_at) loadTabs(); });
const saveMap = () => map.post('/settings/mapping', { preserveScroll: true });

const rules = useForm({ ...props.rules });
const RULES = [
    ['target_cpa', 'تكلفة البيع المستهدفة (ج.م)', 'من غيرها القرار المقترح مش بيظهر.'], ['min_spend', 'أقل صرف قبل الحكم (ج.م)', 'فاضي = نفس تكلفة البيع المستهدفة.'],
    ['scale_pct', 'زوّد لو التكلفة لحد كام % من المستهدف', ''], ['stop_pct', 'وقّف لو التكلفة وصلت كام % من المستهدف', ''],
    ['min_orders', 'أقل عدد أوردرات قبل "زوّد"', ''], ['max_frequency', 'أعلى تكرار مقبول', ''], ['cpa_rise_pct', 'نبّهني لو تكلفة البيع زادت كام % في أسبوع', ''],
];

const pass = useForm({ current_password: '', password: '', password_confirmation: '' });
const savePass = () => pass.post('/password', { preserveScroll: true, onSuccess: () => pass.reset() });
</script>

<template>
    <Head title="الإعدادات" />
    <div class="max-w-3xl mx-auto space-y-5">
        <h1 class="text-xl font-bold">الإعدادات</h1>

        <form class="card p-5 space-y-4" @submit.prevent="saveMeta">
            <h2 class="text-base font-bold">حساب Meta الإعلاني</h2>
            <Notice v-if="flash('meta')" :kind="flash('meta').ok ? 'ok' : 'bad'">{{ flash('meta').text }}</Notice>
            <div>
                <label class="label" for="token">Access Token</label>
                <input id="token" v-model="meta.meta_token" type="password" dir="ltr" autocomplete="off" class="field" :placeholder="m.token_last4 ? `••••••••${m.token_last4}` : ''" />
                <p class="hint">محتاج صلاحية ads_read بس. الأفضل توكن System User من Business Settings لأنه مش بينتهي بسرعة.{{ m.token_last4 ? ' سيب الخانة فاضية لو مش هتغيره.' : '' }}</p>
                <p v-if="meta.errors.meta_token" class="text-bad">{{ meta.errors.meta_token }}</p>
            </div>
            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="label" for="acc">رقم الحساب الإعلاني</label>
                    <input id="acc" v-model="meta.meta_account_id" dir="ltr" required class="field" placeholder="act_1234567890" />
                    <p v-if="meta.errors.meta_account_id" class="text-bad">{{ meta.errors.meta_account_id }}</p>
                </div>
                <div>
                    <label class="label" for="ver">إصدار Graph API</label>
                    <input id="ver" v-model="meta.meta_api_version" dir="ltr" required class="field" placeholder="v25.0" />
                    <p v-if="meta.errors.meta_api_version" class="text-bad">{{ meta.errors.meta_api_version }}</p>
                    <p v-else-if="m.version_sunset" class="hint !text-warn">{{ m.api_version }} بيتوقف في Marketing API يوم {{ date(m.version_sunset) }}. غيّره لإصدار أحدث قبلها.</p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button class="btn btn-main" :disabled="meta.processing">{{ meta.processing ? 'بنختبر…' : 'احفظ واختبر' }}</button>
                <button v-if="m.token_last4" type="button" class="btn" :disabled="!!busy" @click="act('post', '/settings/meta/test', 'meta')">{{ busy === 'meta' ? 'بنختبر…' : 'اختبار الاتصال' }}</button>
                <button v-if="m.token_last4" type="button" class="btn text-bad" @click="remove('/settings/meta', 'التوكن')">امسح التوكن</button>
                <span v-if="m.tested_at" class="text-soft">آخر اختبار ناجح: {{ time(m.tested_at, tz) }}</span>
            </div>
        </form>

        <form class="card p-5 space-y-4" @submit.prevent="saveGoogle">
            <h2 class="text-base font-bold">شيت المبيعات</h2>
            <Notice v-if="flash('google')" :kind="flash('google').ok ? 'ok' : 'bad'">{{ flash('google').text }}</Notice>
            <div>
                <label class="label" for="key">ملف Service Account (JSON)</label>
                <input id="key" ref="fileInput" type="file" accept=".json,application/json" class="field !h-auto py-2" @change="google.key_file = $event.target.files[0]" />
                <p v-if="g.client_email" class="hint">المفتاح محفوظ (••••{{ g.key_last4 }}). شارك الشيت كـ Viewer مع: <span class="num select-all break-all">{{ g.client_email }}</span></p>
                <p v-if="google.errors.key_file" class="text-bad">{{ google.errors.key_file }}</p>
            </div>
            <div>
                <label class="label" for="sheet">رابط الشيت</label>
                <input id="sheet" v-model="google.sheet_url" dir="ltr" required class="field" placeholder="https://docs.google.com/spreadsheets/d/…" />
                <p class="hint">قراءة فقط. الداشبورد مش بيكتب في الشيت.</p>
                <p v-if="google.errors.sheet_url" class="text-bad">{{ google.errors.sheet_url }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button class="btn btn-main" :disabled="google.processing">{{ google.processing ? 'بنختبر…' : 'احفظ واختبر' }}</button>
                <button v-if="g.client_email" type="button" class="btn" :disabled="!!busy" @click="act('post', '/settings/google/test', 'google')">{{ busy === 'google' ? 'بنختبر…' : 'اختبار الاتصال' }}</button>
                <button v-if="g.client_email" type="button" class="btn text-bad" @click="remove('/settings/google', 'المفتاح')">امسح المفتاح</button>
                <span v-if="g.tested_at" class="text-soft">آخر اختبار ناجح: {{ time(g.tested_at, tz) }}</span>
            </div>
        </form>

        <form v-if="g.client_email && g.sheet_url" class="card p-5 space-y-4" @submit.prevent="saveMap">
            <h2 class="text-base font-bold">التابات والأعمدة</h2>
            <Notice v-if="flash('mapping')" kind="ok">{{ flash('mapping').text }}</Notice>
            <Notice v-if="mapError" kind="bad">{{ mapError }}</Notice>
            <p v-if="!tabs.length" class="text-soft">اختبر الاتصال الأول عشان التابات تظهر.</p>
            <template v-else>
                <fieldset>
                    <legend class="label">تابات المبيعات</legend>
                    <div class="flex flex-wrap gap-x-5 gap-y-2"><label v-for="t in tabs" :key="t" class="flex items-center gap-2"><input v-model="map.sales_tabs" type="checkbox" :value="t" @change="run(loadHeaders)" /> {{ t }}</label></div>
                    <p class="hint">لو اخترت أكتر من تاب، لازم عناوين الأعمدة تكون واحدة فيهم.</p>
                    <p v-if="map.errors.sales_tabs" class="text-bad">{{ map.errors.sales_tabs }}</p>
                </fieldset>
                <div class="grid sm:grid-cols-2 gap-4">
                    <div><label class="label" for="ct">تاب الأكواد</label><select id="ct" v-model="map.codes_tab" class="field" @change="run(loadHeaders)"><option value="">من غير</option><option v-for="t in tabs" :key="t">{{ t }}</option></select></div>
                    <div><label class="label" for="hr">رقم صف العناوين</label><input id="hr" v-model.number="map.header_row" type="number" min="1" max="50" class="field" @change="run(loadHeaders)" /></div>
                </div>
                <div v-for="[title, spec, key, list] in [['أعمدة المبيعات', SALES, 'sales_columns', headers.sales], ['أعمدة الأكواد', CODES, 'codes_columns', headers.codes]]" v-show="list.length" :key="key">
                    <h3 class="font-bold mb-2">{{ title }}</h3>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div v-for="([label], f) in spec" :key="f">
                            <label class="label" :for="`${key}-${f}`">{{ label }}</label>
                            <select :id="`${key}-${f}`" v-model="map[key][f]" class="field"><option value="">اختار العمود</option><option v-for="h in list" :key="h" :value="h">{{ h }}</option></select>
                            <p v-if="map.errors[`${key}.${f}`]" class="text-bad">{{ map.errors[`${key}.${f}`] }}</p>
                        </div>
                    </div>
                </div>
                <button class="btn btn-main" :disabled="map.processing || busy === 'map' || !headers.sales.length">{{ busy === 'map' ? 'بنقرا الشيت…' : 'احفظ الربط' }}</button>
            </template>
        </form>

        <form id="rules" class="card p-5 space-y-4" @submit.prevent="rules.post('/settings/rules', { preserveScroll: true })">
            <h2 class="text-base font-bold">قواعد القرار والتنبيهات</h2>
            <Notice v-if="flash('rules')" kind="ok">{{ flash('rules').text }}</Notice>
            <div class="grid sm:grid-cols-2 gap-4">
                <div v-for="[k, l, h] in RULES" :key="k"><label class="label" :for="k">{{ l }}</label><input :id="k" v-model="rules[k]" type="number" step="any" min="0" class="field" />
                    <p v-if="h" class="hint">{{ h }}</p><p v-if="rules.errors[k]" class="text-bad">{{ rules.errors[k] }}</p></div>
            </div>
            <p class="text-soft">القرار اقتراح بس. الداشبورد مش بيغيّر أي حاجة في الإعلانات.</p>
            <button class="btn btn-main" :disabled="rules.processing">احفظ القواعد</button>
        </form>

        <form class="card p-5 space-y-4" @submit.prevent="savePass">
            <h2 class="text-base font-bold">كلمة السر</h2>
            <Notice v-if="page.props.flash && !page.props.flash.section" kind="ok">{{ page.props.flash.text }}</Notice>
            <div class="grid sm:grid-cols-3 gap-3">
                <div v-for="[f, l, a] in [['current_password', 'الحالية', 'current-password'], ['password', 'الجديدة', 'new-password'], ['password_confirmation', 'تأكيد الجديدة', 'new-password']]" :key="f">
                    <label class="label" :for="f">{{ l }}</label><input :id="f" v-model="pass[f]" type="password" dir="ltr" required :autocomplete="a" class="field" />
                    <p v-if="pass.errors[f]" class="text-bad">{{ pass.errors[f] }}</p>
                </div>
            </div>
            <button class="btn" :disabled="pass.processing">غيّر كلمة السر</button>
        </form>
    </div>
</template>
