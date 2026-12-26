<script setup>
import { ref, watch } from 'vue';
import Notice from './Notice.vue';
import { dec, pct } from '../format';
// السبب المتوقع من الأرقام والـ Tags، من غير تحليل محتوى الفيديو.
const props = defineProps({ adId: String, since: String, until: String, against: Array });
const VERDICT = { success: ['غالباً ناجح', 'text-good'], fail: ['غالباً ضعيف', 'text-bad'], mixed: ['في النص', 'text-warn'], early: ['لسه بدري نحكم', 'text-soft'] };
const data = ref(null), error = ref(''), busy = ref(false);
let request = 0;
watch(() => [props.adId, props.since, props.until, props.against?.join()], () => { request++; data.value = null; error.value = ''; busy.value = false; });
const load = async () => {
    if (data.value) return (data.value = null);
    const mine = ++request;
    busy.value = true; error.value = '';
    try {
        const q = new URLSearchParams({ since: props.since, until: props.until, ...(props.against?.length ? { against: props.against.join() } : {}) });
        const r = await fetch(`/items/${props.adId}/explain?${q}`, { headers: { Accept: 'application/json' } });
        if (!r.ok) throw 0;
        const j = await r.json();
        if (mine === request) data.value = j;
    } catch { if (mine === request) error.value = 'التحليل محملش. جرب تاني.'; } finally { if (mine === request) busy.value = false; }
};
const show = (f) => (['cpm', 'frequency'].includes(f.key) ? dec(f.value) : pct(f.value));
const avg = (f) => (f.key === 'cpm' ? dec(f.average) : pct(f.average));
const wins = (r) => r.mine != null && (r.high ? r.mine > r.theirs : r.mine < r.theirs);
const cell = (r, v) => (r.pct ? pct(v) : dec(v));
</script>
<template>
    <div>
        <button type="button" class="btn w-full" :disabled="busy" :aria-expanded="!!data" @click="load">{{ busy ? 'بيحسب…' : data ? 'اقفل التحليل' : 'ليه نجح أو فشل؟' }}</button>
        <Notice v-if="error" kind="bad" class="mt-2">{{ error }}</Notice>
        <div v-if="data" class="mt-3 space-y-3 max-w-md whitespace-normal">
            <div>
                <p class="font-bold text-base" :class="VERDICT[data.verdict][1]">{{ VERDICT[data.verdict][0] }}</p>
                <p>{{ data.why }}</p>
                <p v-if="data.verdict !== 'early' && !data.sure" class="text-soft text-xs mt-1">البيانات لسه قليلة، فاعتبره مؤشر أولي.</p>
            </div>
            <div v-if="data.strengths.length">
                <h3 class="font-bold text-good">{{ data.verdict === 'success' ? 'غالباً نجح عشان' : 'نقط قوته' }}</h3>
                <ul class="space-y-1.5 mt-1"><li v-for="f in data.strengths" :key="f.key"><b>{{ f.text }}.</b><span class="block text-soft text-xs">{{ f.label }}: {{ show(f) }}، والمتوسط {{ avg(f) }}</span></li></ul>
            </div>
            <div v-if="data.weaknesses.length">
                <h3 class="font-bold text-bad">{{ data.verdict === 'fail' ? 'غالباً ضعيف عشان' : 'محتاج تحسين' }}</h3>
                <ul class="space-y-1.5 mt-1"><li v-for="f in data.weaknesses" :key="f.key"><b>{{ f.text }}.</b><span class="block text-soft text-xs">{{ f.label }}: {{ show(f) }}<template v-if="f.average != null">، والمتوسط {{ avg(f) }}</template><template v-if="f.maybe">. الأوردرات قليلة، فالفرق ده ممكن يكون صدفة</template></span><span class="block">{{ f.tip }}</span></li></ul>
            </div>
            <p v-if="data.verdict === 'fail' && data.peers && data.strengths.length && !data.weaknesses.length" class="text-soft">الأرقام مش مبينة سبب واضح لضعفه. السبب غالباً في العرض أو المتابعة بعد الرسالة.</p>
            <p v-if="!data.peers" class="text-soft">مفيش إعلانات تانية {{ data.selected ? 'مختارة' : 'من نفس النوع' }} صرفت في الفترة دي عشان يتقارن بيها.</p>
            <p v-else-if="!data.strengths.length && !data.weaknesses.length" class="text-soft">مفيش فرق واضح بين أرقامه وباقي الإعلانات. لو النتيجة مختلفة، فالسبب غالباً في المحتوى أو العرض أو المتابعة، ودي حاجات الأرقام مبتوضحهاش.</p>
            <details v-if="data.versus">
                <summary class="font-semibold text-brand">قارنه بأحسن إعلان تاني: {{ data.versus.name }}</summary>
                <table class="w-full mt-2 text-xs"><thead><tr><th class="t">المؤشر</th><th class="t">ده</th><th class="t">{{ data.versus.name }}</th></tr></thead>
                    <tbody><tr v-for="r in data.versus.rows" :key="r.label"><td class="t">{{ r.label }}</td><td class="t" :class="wins(r) && 'font-bold text-good'"><span class="num">{{ cell(r, r.mine) }}</span></td><td class="t" :class="!wins(r) && r.mine !== r.theirs && 'font-bold text-good'"><span class="num">{{ cell(r, r.theirs) }}</span></td></tr></tbody></table>
            </details>
            <div v-if="data.tags.length">
                <h3 class="font-bold">اللي بيتكرر في إعلاناتك</h3>
                <p v-for="t in data.tags" :key="t.label">{{ t.label }}: {{ t.metric }} {{ dec(t.cost) }} في {{ t.ads }} إعلانات، مقابل {{ dec(t.others_cost) }} في {{ t.others }} إعلانات مختلفة.</p>
            </div>
            <p class="text-soft text-xs border-t border-line pt-2">سبب متوقع من الأرقام{{ data.peers ? ` بالمقارنة مع ${data.peers} إعلان ${data.selected ? 'اخترتهم' : 'من نفس النوع'}` : '' }}، مش من محتوى الـ{{ data.video ? 'فيديو' : 'تصميم' }} نفسه.</p>
        </div>
    </div>
</template>
<style scoped>
@reference "../../css/app.css";
.t { @apply text-start py-1 pe-2 border-b border-line; }
</style>
