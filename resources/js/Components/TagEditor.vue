<script setup>
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import { TAGS } from '../columns';
const props = defineProps({ adId: String, tags: Object, options: Object });
const read = () => ({ hook: props.tags?.hook ?? '', offer: props.tags?.offer ?? '', format: props.tags?.format ?? '' });
const form = useForm({ tags: read() });
watch(() => props.adId, () => (form.tags = read()));
const HINT = { hook: 'سؤال، قصة، رقم…', offer: 'خصم، تقسيط…', format: 'موشن، استاتيك، UGC…' };
</script>
<template>
    <form class="space-y-2" @submit.prevent="form.post(`/items/${adId}/tags`, { preserveScroll: true, preserveState: true })">
        <div v-for="(label, k) in TAGS" :key="k" class="flex items-center gap-2">
            <label :for="`${adId}-${k}`" class="w-24 shrink-0 font-semibold">{{ label }}</label>
            <input :id="`${adId}-${k}`" v-model="form.tags[k]" :list="`${adId}-${k}-list`" maxlength="60" :placeholder="HINT[k]" class="field !h-9 min-w-0" />
            <datalist :id="`${adId}-${k}-list`"><option v-for="o in options[k]" :key="o" :value="o" /></datalist>
        </div>
        <button class="btn !h-8" :disabled="form.processing">{{ form.recentlySuccessful ? 'اتحفظت' : 'احفظ الـ Tags' }}</button>
    </form>
</template>
