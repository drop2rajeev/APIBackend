import { createApp } from 'vue';
import '../../css/shared/design.css';
import '../../css/client/client.css';
import App from './App.vue';
import router from './router.js';

// Theme: remembered per browser, follows the system on the first visit (as design.js).
document.documentElement.dataset.theme = localStorage.getItem('theme') ?? (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');

createApp(App).use(router).mount('#app');
