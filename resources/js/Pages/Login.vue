<script>export default { layout: null };</script>
<script setup>
import { Head, useForm } from '@inertiajs/vue3';
const form = useForm({ email: '', password: '', remember: false });
</script>
<template>
    <Head title="دخول" />
    <main class="min-h-screen grid place-items-center p-4">
        <form class="card w-full max-w-sm p-6 space-y-4" @submit.prevent="form.post('/login', { onFinish: () => form.reset('password') })">
            <h1 class="text-xl font-bold">دخول داشبورد الإعلانات</h1>
            <div>
                <label class="label" for="email">الإيميل</label>
                <input id="email" v-model="form.email" type="email" dir="ltr" autocomplete="username" required autofocus class="field" />
                <p v-if="form.errors.email" class="text-bad mt-1">{{ form.errors.email }}</p>
            </div>
            <div>
                <label class="label" for="password">كلمة السر</label>
                <input id="password" v-model="form.password" type="password" dir="ltr" autocomplete="current-password" required class="field" />
                <p v-if="form.errors.password" class="text-bad mt-1">{{ form.errors.password }}</p>
            </div>
            <label class="flex items-center gap-2"><input v-model="form.remember" type="checkbox" /> افتكرني على الجهاز ده</label>
            <button class="btn btn-main w-full !h-10" :disabled="form.processing">دخول</button>
        </form>
    </main>
</template>
