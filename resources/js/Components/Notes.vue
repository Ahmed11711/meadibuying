<script setup>
import { router, useForm } from '@inertiajs/vue3';
import { day } from '../format';
const props = defineProps({ entityId: String, notes: Array, today: String });
const form = useForm({ date: props.today, body: '' });
const save = () => form.post(`/items/${props.entityId}/notes`, { preserveScroll: true, preserveState: true, onSuccess: () => form.reset('body') });
const remove = (id) => window.confirm('تمسح الملاحظة؟') && router.delete(`/notes/${id}`, { preserveScroll: true, preserveState: true });
</script>
<template>
    <section>
        <h2 class="font-bold text-base mb-2">سجل الملاحظات</h2>
        <form class="space-y-2" @submit.prevent="save">
            <textarea v-model="form.body" required maxlength="1000" rows="2" class="field !h-auto py-2" placeholder="مثلاً: زودت الميزانية لـ 500" aria-label="الملاحظة"></textarea>
            <p v-if="form.errors.body" class="text-bad">{{ form.errors.body }}</p>
            <div class="flex gap-2"><input v-model="form.date" type="date" required class="field !h-9 !w-auto" aria-label="تاريخ الملاحظة" /><button class="btn" :disabled="form.processing">سجّل</button></div>
        </form>
        <ul class="mt-3 space-y-2">
            <li v-for="n in notes" :key="n.id" class="border-t border-line pt-2"><p class="whitespace-pre-line break-words">{{ n.body }}</p><p class="text-xs text-soft">{{ day(n.date) }}<template v-if="n.user">، {{ n.user }}</template> <button v-if="n.mine" class="hover:underline ms-2" @click="remove(n.id)">امسح</button></p></li>
        </ul>
    </section>
</template>
