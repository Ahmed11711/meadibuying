<script setup>
import { onMounted, ref } from 'vue';
import AdPreview from './AdPreview.vue';
defineProps({ ad: Object, formats: Array });
const emit = defineEmits(['close']);
const dialog = ref(null);
onMounted(() => dialog.value.showModal());
</script>
<template>
    <dialog ref="dialog" class="m-auto w-[min(26rem,calc(100vw-2rem))] max-h-[92vh] overflow-y-auto rounded-lg p-4 backdrop:bg-ink/50" @close="emit('close')" @click.self="dialog.close()">
        <div class="flex items-start gap-3 mb-3">
            <h2 class="font-bold text-base me-auto break-words min-w-0">{{ ad.name }}</h2>
            <button class="btn !h-8" @click="dialog.close()">اقفل</button>
        </div>
        <AdPreview :ad="ad" :formats="formats" />
    </dialog>
</template>
