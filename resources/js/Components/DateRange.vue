<script setup>
import { computed, ref, watch } from 'vue';
const props = defineProps({ since: String, until: String, today: String });
const emit = defineEmits(['change']);
const from = ref(props.since), to = ref(props.until);
watch(() => [props.since, props.until], ([a, b]) => { from.value = a; to.value = b; });

const shift = (ymd, n) => { const d = new Date(`${ymd}T00:00:00Z`); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
const presets = computed(() => {
    const t = props.today, y = shift(t, -1), month = `${t.slice(0, 7)}-01`, lastEnd = shift(month, -1);
    return [['النهارده', t, t], ['امبارح', y, y], ['آخر 7 أيام', shift(t, -6), t], ['آخر 14 يوم', shift(t, -13), t], ['آخر 30 يوم', shift(t, -29), t], ['الشهر ده', month, t], ['الشهر اللي فات', `${lastEnd.slice(0, 7)}-01`, lastEnd]];
});
const current = computed(() => presets.value.findIndex(([, a, b]) => a === props.since && b === props.until));
const pick = (e) => { const p = presets.value[e.target.value]; if (p) emit('change', { since: p[1], until: p[2] }); };
const custom = () => { if (from.value && to.value && from.value <= to.value && (from.value !== props.since || to.value !== props.until)) emit('change', { since: from.value, until: to.value }); };
</script>
<template>
    <div class="flex flex-wrap items-center gap-2">
        <select class="field !w-auto !h-9" aria-label="الفترة" :value="current" @change="pick">
            <option :value="-1" disabled>فترة مخصصة</option>
            <option v-for="(p, i) in presets" :key="i" :value="i">{{ p[0] }}</option>
        </select>
        <input v-model="from" type="date" class="field !w-auto !h-9" aria-label="من" :max="today" @change="custom" />
        <span class="text-soft">إلى</span>
        <input v-model="to" type="date" class="field !w-auto !h-9" aria-label="إلى" :max="today" @change="custom" />
    </div>
</template>
