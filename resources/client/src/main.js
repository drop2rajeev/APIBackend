import { createApp } from 'vue';
import '../../css/shared/design.css';
import '../../css/client/client.css';
import App from './App.vue';
import router from './router.js';

// Theme: remembered per browser, follows the system on the first visit (as design.js).
const systemTheme = matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
document.documentElement.dataset.theme = localStorage.getItem('theme') ?? systemTheme;

createApp(App).use(router).mount('#app');
