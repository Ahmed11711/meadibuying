<script setup>
import { computed, ref } from 'vue';
import { day } from '../format';
const props = defineProps({ title: String, points: Array, format: Function, unit: { type: String, default: '' } });
const hover = ref(null);
const max = computed(() => Math.max(...props.points.map((p) => p.value), 0) || 1);
</script>
<template>
    <figure>
        <figcaption class="flex justify-between gap-3 mb-2">
            <span class="font-semibold">{{ title }}</span>
            <span class="text-soft" aria-live="polite">
                <template v-if="hover !== null">{{ day(points[hover].date) }}: <b class="num text-ink">{{ format(points[hover].value) }}</b> {{ unit }}</template>
                <template v-else>أعلى يوم: <span class="num">{{ format(max) }}</span> {{ unit }}</template>
            </span>
        </figcaption>
        <!-- الوقت من اليمين للشمال زي القراءة -->
        <div class="flex items-end gap-0.5 h-32 border-b border-line" @mouseleave="hover = null">
            <button v-for="(p, i) in points" :key="p.date" type="button" class="group flex-1 h-full flex items-end min-w-0 !outline-offset-0"
                :aria-label="`${day(p.date)}: ${format(p.value)} ${unit}`" @mouseenter="hover = i" @focus="hover = i" @blur="hover = null">
                <span class="w-full max-w-6 mx-auto rounded-t bg-brand" :class="hover !== null && hover !== i && 'opacity-40'"
                    :style="{ height: p.value ? `max(2px, ${(p.value / max) * 100}%)` : '0' }"></span>
            </button>
        </div>
        <div class="flex justify-between text-xs text-soft mt-1" v-if="points.length"><span>{{ day(points[0].date) }}</span><span v-if="points.length > 1">{{ day(points.at(-1).date) }}</span></div>
    </figure>
</template>
