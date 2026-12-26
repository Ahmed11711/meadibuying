<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import Notice from './Notice.vue';
import Thumb from './Thumb.vue';

// الإعلان زي ما بيظهر للمستخدم، من معاينة Meta الرسمية.
const props = defineProps({ ad: Object, formats: Array });
const NAMES = { MOBILE_FEED_STANDARD: 'فيد فيسبوك', FACEBOOK_REELS_MOBILE: 'ريلز فيسبوك', FACEBOOK_STORY_MOBILE: 'ستوري فيسبوك', INSTAGRAM_STANDARD: 'فيد إنستجرام', INSTAGRAM_STORY: 'ستوري إنستجرام', INSTAGRAM_REELS: 'ريلز إنستجرام' };
const format = ref(props.formats[0]), data = ref(null), error = ref(''), box = ref(null), width = ref(320);
let request = 0;

const load = async () => {
    const mine = ++request;
    data.value = null; error.value = '';
    try {
        const r = await fetch(`/items/${props.ad.id}/preview?format=${format.value}`, { headers: { Accept: 'application/json' } });
        const j = await r.json();
        if (mine !== request) return;
        r.ok ? (data.value = j) : (error.value = j.message || 'المعاينة محملتش.');
    } catch { if (mine === request) error.value = 'المعاينة محملتش. راجع الاتصال وجرب تاني.'; }
};
watch([() => props.ad.id, format], load);
let watcher;
onMounted(() => { load(); watcher = new ResizeObserver(([e]) => (width.value = e.contentRect.width)); watcher.observe(box.value); });
onBeforeUnmount(() => { request++; watcher?.disconnect(); });
const scale = computed(() => (data.value ? Math.min(1, width.value / data.value.width) : 1));
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap gap-1.5" role="group" aria-label="مكان الظهور">
            <button v-for="f in formats" :key="f" type="button" class="rounded-md border px-2.5 h-8 text-xs font-semibold" :aria-pressed="format === f"
                :class="format === f ? 'bg-brand border-brand text-white' : 'border-line hover:border-soft'" @click="format = f">{{ NAMES[f] ?? f }}</button>
        </div>
        <div ref="box">
            <div v-if="data" class="mx-auto overflow-hidden rounded-lg border border-line bg-white" :style="{ width: `${data.width * scale}px`, height: `${data.height * scale}px` }">
                <iframe :src="data.src" :title="`إعلان ${ad.name}`" :width="data.width" :height="data.height" dir="ltr" class="block origin-top-right"
                    :style="{ transform: `scale(${scale})` }" sandbox="allow-scripts allow-same-origin allow-popups" allow="autoplay; encrypted-media; fullscreen"></iframe>
            </div>
            <template v-else>
                <Thumb :src="ad.thumb" :video="ad.is_video" class="w-full aspect-square" :class="!error && 'opacity-60'" />
                <p v-if="!error" class="text-soft mt-2">الإعلان بيتحمّل من Meta…</p>
            </template>
        </div>
        <Notice v-if="error" kind="bad">{{ error }}</Notice>
        <div class="flex flex-wrap gap-x-4 gap-y-1 font-semibold text-brand">
            <a v-if="ad.copy?.post" :href="ad.copy.post" target="_blank" rel="noopener noreferrer" class="hover:underline">البوست على فيسبوك</a>
            <a v-if="ad.copy?.instagram" :href="ad.copy.instagram" target="_blank" rel="noopener noreferrer" class="hover:underline">على إنستجرام</a>
            <a v-if="ad.preview_link" :href="ad.preview_link" target="_blank" rel="noopener noreferrer" class="hover:underline">رابط معاينة للمشاركة</a>
        </div>
        <details v-if="ad.copy?.body || ad.copy?.title">
            <summary class="font-semibold">نص الإعلان</summary>
            <p v-if="ad.copy.title" class="font-bold mt-2">{{ ad.copy.title }}</p>
            <p v-if="ad.copy.body" class="whitespace-pre-line mt-1">{{ ad.copy.body }}</p>
        </details>
    </div>
</template>
