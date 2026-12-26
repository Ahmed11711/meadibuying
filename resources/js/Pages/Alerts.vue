<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import Notice from '../Components/Notice.vue';
const props = defineProps({ alerts: Array, rules: Object });
const TYPES = { rejected: 'مرفوض أو فيه مشكلة', no_sales: 'صرف من غير مبيعات', cpa_up: 'تكلفة البيع زادت', frequency: 'تكرار عالي' };
const type = ref('');
const count = (t) => props.alerts.filter((a) => a.type === t).length;
const list = computed(() => props.alerts.filter((a) => !type.value || a.type === type.value));
</script>
<template>
    <Head title="التنبيهات" />
    <div class="max-w-4xl mx-auto space-y-4">
        <div><h1 class="text-xl font-bold">التنبيهات</h1><p class="text-soft">آخر 7 أيام، على مستوى الإعلان.</p></div>
        <Notice v-if="!rules.target_cpa && !rules.min_spend" kind="warn">تنبيه "صرف من غير مبيعات" محتاج تحدد تكلفة البيع المستهدفة. <Link href="/settings#rules" class="underline font-bold">حددها من الإعدادات</Link></Notice>
        <div class="flex flex-wrap gap-2" role="group" aria-label="نوع التنبيه">
            <button class="btn" :class="!type && '!bg-tint !border-brand'" :aria-pressed="!type" @click="type = ''">الكل <span class="num">{{ alerts.length }}</span></button>
            <button v-for="(l, t) in TYPES" :key="t" class="btn" :class="type === t && '!bg-tint !border-brand'" :aria-pressed="type === t" @click="type = t">{{ l }} <span class="num">{{ count(t) }}</span></button>
        </div>
        <ul class="card">
            <li v-for="(a, i) in list" :key="i" class="flex flex-wrap items-baseline gap-x-4 gap-y-1 p-4 border-b border-line last:border-0">
                <span class="font-bold w-40 shrink-0" :class="a.level === 1 ? 'text-bad' : 'text-warn'">{{ TYPES[a.type] }}</span>
                <div class="min-w-0 flex-1 basis-64"><Link :href="`/items/${a.ad.id}`" class="font-semibold text-brand hover:underline">{{ a.ad.name || a.ad.id }}</Link> <span class="text-soft text-xs">{{ a.ad.campaign }}</span><p>{{ a.text }}</p></div>
            </li>
            <li v-if="!list.length" class="p-6 text-soft">مفيش تنبيهات من النوع ده دلوقتي.</li>
        </ul>
    </div>
</template>
