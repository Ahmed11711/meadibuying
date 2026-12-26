<script setup>
import { DECISION } from '../columns';
defineProps({ decision: Object, full: Boolean });
</script>
<template>
    <span v-if="!decision">—</span>
    <span v-else :title="decision.reason" class="block" :class="!full && 'w-56 whitespace-normal'">
        <b :class="DECISION[decision.action][1]">{{ DECISION[decision.action][0] }}</b>
        <span class="block text-xs text-soft">{{ decision.reason }}</span>
    </span>
</template>
