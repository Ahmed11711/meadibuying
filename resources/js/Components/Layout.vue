<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
const page = usePage();
const links = [['/', 'الإعلانات'], ['/videos', 'الفيديوهات'], ['/sales', 'المبيعات'], ['/reports', 'التقارير'], ['/alerts', 'التنبيهات'], ['/team', 'الأداء والأقساط'], ['/settings', 'الإعدادات']];
const active = (href) => (href === '/' ? !/^\/(settings|videos|sales|reports|alerts|team)/.test(page.url) : page.url.startsWith(href));
</script>

<template>
    <div class="min-h-screen">
        <header class="print:hidden bg-card border-b border-line">
            <div class="max-w-[1600px] mx-auto px-4 h-14 flex items-center gap-6">
                <span class="font-bold text-base hidden lg:block whitespace-nowrap">داشبورد الإعلانات</span>
                <nav class="flex h-full gap-1 overflow-x-auto min-w-0">
                    <Link v-for="[href, text] in links" :key="href" :href="href" :aria-current="active(href) ? 'page' : null"
                        class="flex items-center px-3 border-b-2 font-semibold whitespace-nowrap"
                        :class="active(href) ? 'border-brand text-brand' : 'border-transparent text-soft hover:text-ink'">{{ text }}</Link>
                </nav>
                <span class="ms-auto text-soft truncate hidden md:block">{{ page.props.auth.user?.name }}</span>
                <button class="btn max-md:ms-auto shrink-0" @click="router.post('/logout')">خروج</button>
            </div>
        </header>
        <main class="max-w-[1600px] mx-auto px-4 py-5"><slot /></main>
    </div>
</template>
