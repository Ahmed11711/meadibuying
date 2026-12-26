<script setup>
import { ref, watch } from 'vue';
const props = defineProps({ src: String, video: Boolean });
const broken = ref(false);
watch(() => props.src, () => (broken.value = false));
</script>
<template>
    <span class="relative inline-block overflow-hidden rounded bg-tint shrink-0">
        <img v-if="src && !broken" :src="src" alt="" loading="lazy" referrerpolicy="no-referrer" class="size-full object-cover" @error="broken = true" />
        <span v-else class="absolute inset-0 grid place-items-center text-[10px] text-brand-deep">{{ video ? 'فيديو' : 'صورة' }}</span>
    </span>
</template>
