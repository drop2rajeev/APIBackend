import { createRouter, createWebHistory } from 'vue-router';
import { session } from './api.js';

const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', component: () => import('./pages/Home.vue'), meta: { signedIn: true } },
        { path: '/login', component: () => import('./pages/Login.vue'), meta: { signedOut: true } },
        { path: '/signup', component: () => import('./pages/Signup.vue'), meta: { signedOut: true } },
        { path: '/forgot-password', component: () => import('./pages/ForgotPassword.vue') },
        { path: '/reset-password', component: () => import('./pages/ResetPassword.vue') },
        { path: '/verify-email', component: () => import('./pages/VerifyEmail.vue') },
        { path: '/auth/:provider/callback', component: () => import('./pages/SocialCallback.vue'), meta: { signedOut: true } },
        // Hidden testing tool: only in the dev server, so a production build never contains it.
        ...(import.meta.env.DEV ? [{ path: '/dev/clear-limits', component: () => import('./pages/DevClearLimits.vue') }] : []),
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

router.beforeEach((to) => {
    if (to.meta.signedIn && !session.value) {
        return { path: '/login', replace: true };
    }
    if (to.meta.signedOut && session.value) {
        return { path: '/', replace: true };
    }
});

export default router;
