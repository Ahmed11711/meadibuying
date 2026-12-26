<script setup>
import { computed } from 'vue';
import { STATUS } from '../format';
const props = defineProps({ status: String });
const s = computed(() => STATUS[props.status] ?? [props.status ?? 'غير معروف', 'off']);
const dot = { good: 'bg-good', warn: 'bg-warn', bad: 'bg-bad', off: 'bg-soft/50' };
const ink = { good: 'text-good', warn: 'text-warn', bad: 'text-bad', off: 'text-soft' };
</script>
<template>
    <span class="inline-flex items-center gap-1.5 whitespace-nowrap font-medium" :class="ink[s[1]]">
        <span class="size-2 rounded-full" :class="dot[s[1]]"></span>{{ s[0] }}
    </span>
</template>
