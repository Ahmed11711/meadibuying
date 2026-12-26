<script setup>
import { onMounted, ref } from 'vue';
import AdPreview from './AdPreview.vue';
import Explain from './Explain.vue';
defineProps({ ad: Object, formats: Array, since: String, until: String, against: Array });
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
        <Explain :ad-id="ad.id" :since="since" :until="until" :against="against" class="mt-3" />
    </dialog>
</template>
