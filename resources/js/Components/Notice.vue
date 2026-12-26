<script setup>
defineProps({ kind: { type: String, default: 'info' } });
const styles = { info: 'bg-tint text-brand-deep', ok: 'bg-tint text-good', warn: 'bg-warn-tint text-warn', bad: 'bg-bad-tint text-bad' };
</script>
<template>
    <div role="status" class="rounded-md px-3 py-2 font-medium" :class="styles[kind]"><slot /></div>
</template>
