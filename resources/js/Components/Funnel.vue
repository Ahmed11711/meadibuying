<script setup>
import { computed } from 'vue';
import { int, pct } from '../format';
const props = defineProps({ funnel: Object });
const top = computed(() => props.funnel.steps[0].value || 1);
const weak = computed(() => props.funnel.steps.find((s) => s.key === props.funnel.weakest));
</script>
<template>
    <section>
        <h2 class="font-bold text-base">القمع</h2>
        <p class="text-soft mb-3">
            <template v-if="weak">أضعف خطوة: <b class="text-warn">الوصول لـ "{{ weak.label }}"</b> بنسبة {{ pct(weak.rate) }}، ومتوسط إعلاناتك {{ pct(weak.average) }}.</template>
            <template v-else>مفيش خطوة أقل من متوسط إعلاناتك في الفترة دي.</template>
        </p>
        <ol class="space-y-2">
            <li v-for="s in funnel.steps" :key="s.key" class="grid grid-cols-[7rem_1fr] items-center gap-3">
                <span class="font-semibold">{{ s.label }}</span>
                <div><div class="flex flex-wrap gap-x-3"><b class="num">{{ int(s.value) }}</b><span v-if="s.rate !== null" :class="s.key === funnel.weakest ? 'text-warn font-bold' : 'text-soft'">{{ pct(s.rate) }} من اللي قبلها<template v-if="s.average !== null"> (المتوسط {{ pct(s.average) }})</template></span></div>
                    <span class="block h-2 mt-1 rounded-e" :class="s.key === funnel.weakest ? 'bg-warn' : 'bg-brand'" :style="{ width: s.value ? `max(3px, ${Math.min(100, (s.value / top) * 100)}%)` : 0 }"></span></div>
            </li>
        </ol>
    </section>
</template>
