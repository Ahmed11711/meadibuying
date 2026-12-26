import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import Layout from './Components/Layout.vue';

const pages = import.meta.glob('./Pages/*.vue', { eager: true });

createInertiaApp({
    title: (t) => (t ? `${t} | داشبورد الإعلانات` : 'داشبورد الإعلانات'),
    resolve: (name) => {
        const page = pages[`./Pages/${name}.vue`].default;
        if (page.layout === undefined) page.layout = Layout;
        return page;
    },
    setup: ({ el, App, props, plugin }) => createApp({ render: () => h(App, props) }).use(plugin).mount(el),
    progress: { color: '#0b6b58' },
});
