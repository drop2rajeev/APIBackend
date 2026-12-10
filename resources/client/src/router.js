import { createRouter, createWebHistory } from 'vue-router';
import { AFTER_SIGN_IN_KEY, session } from './api.js';

const router = createRouter({
    history: createWebHistory(),
    routes: [
        // Signed-in pages inside the shell (sidebar, business switcher, bell, profile menu).
        {
            path: '/',
            component: () => import('./Shell.vue'),
            meta: { signedIn: true },
            children: [
                { path: '', component: () => import('./pages/Home.vue'), meta: { signedIn: true } },
                { path: 'businesses', component: () => import('./pages/Businesses.vue'), meta: { signedIn: true } },
                { path: 'business', component: () => import('./pages/Business.vue'), meta: { signedIn: true } },
                { path: 'settings', component: () => import('./pages/Settings.vue'), meta: { signedIn: true } },
                { path: 'employees', component: () => import('./pages/Employees.vue'), meta: { signedIn: true } },
            ],
        },
        // Outside the shell: someone only invited has no business of their own yet.
        { path: '/invites', component: () => import('./pages/Invites.vue'), meta: { signedIn: true } },
        { path: '/workplace', component: () => import('./pages/Workplace.vue'), meta: { signedIn: true } },
        { path: '/onboarding', component: () => import('./pages/Onboarding.vue'), meta: { signedIn: true } },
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
        // The invite link (or any page) opens again right after sign-in.
        sessionStorage.setItem(AFTER_SIGN_IN_KEY, to.fullPath);

        return { path: '/login', replace: true };
    }
    if (to.meta.signedOut && session.value) {
        return { path: '/', replace: true };
    }
});

export default router;
