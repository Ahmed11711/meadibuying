<script setup>
import { computed, onMounted, ref } from 'vue';
const props = defineProps({ columns: Array, selected: Array });
const emit = defineEmits(['close', 'apply']);
const dialog = ref(null), keys = ref([...props.selected]);
onMounted(() => dialog.value.showModal());
const shown = computed(() => keys.value.map((k) => props.columns.find((c) => c.key === k)).filter(Boolean));
const hidden = computed(() => props.columns.filter((c) => !keys.value.includes(c.key)));
const move = (k, by) => { const i = keys.value.indexOf(k), j = i + by; if (j < 0 || j >= keys.value.length) return; keys.value.splice(i, 1); keys.value.splice(j, 0, k); };
const dragged = ref(null);
const drop = (k) => { if (!dragged.value || dragged.value === k) return; const to = keys.value.indexOf(k); keys.value.splice(keys.value.indexOf(dragged.value), 1); keys.value.splice(to, 0, dragged.value); };
</script>
<template>
    <dialog ref="dialog" class="m-auto w-[min(40rem,calc(100vw-2rem))] max-h-[90vh] rounded-lg p-0 backdrop:bg-ink/50" @close="emit('close')" @click.self="dialog.close()">
        <div class="p-4 flex flex-col max-h-[90vh]">
            <h2 class="font-bold text-base mb-3">الأعمدة</h2>
            <div class="grid sm:grid-cols-2 gap-4 overflow-y-auto">
                <div><h3 class="font-semibold text-soft mb-1">ظاهرة بالترتيب</h3>
                    <ul><li v-for="(c, i) in shown" :key="c.key" draggable="true" class="flex items-center gap-1 border-b border-line py-1 cursor-grab" @dragstart="dragged = c.key" @dragover.prevent="drop(c.key)" @dragend="dragged = null">
                        <span class="me-auto">{{ c.label }}</span>
                        <button class="btn !h-7 !px-2" :disabled="!i" :aria-label="`${c.label}: لفوق`" @click="move(c.key, -1)">↑</button>
                        <button class="btn !h-7 !px-2" :disabled="i === shown.length - 1" :aria-label="`${c.label}: لتحت`" @click="move(c.key, 1)">↓</button>
                        <button class="btn !h-7 !px-2" :disabled="shown.length === 1" @click="keys = keys.filter((k) => k !== c.key)">اخفي</button>
                    </li></ul></div>
                <div><h3 class="font-semibold text-soft mb-1">مخفية</h3>
                    <ul><li v-for="c in hidden" :key="c.key" class="flex items-center border-b border-line py-1"><span class="me-auto">{{ c.label }}</span><button class="btn !h-7 !px-2" @click="keys.push(c.key)">اظهر</button></li></ul>
                    <p v-if="!hidden.length" class="text-soft">كل الأعمدة ظاهرة.</p></div>
            </div>
            <div class="flex gap-2 pt-4"><button class="btn btn-main" @click="emit('apply', keys)">طبّق</button><button class="btn" @click="dialog.close()">إلغاء</button></div>
        </div>
    </dialog>
</template>
