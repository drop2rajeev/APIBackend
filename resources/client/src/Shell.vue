<script setup>
import { computed, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { reaches } from './access.js';
import { authApi, signOut } from './api.js';
import { businesses, initialsOf, loadBusinesses } from './businesses.js';
import AppAlert from './components/AppAlert.vue';
import AppDropdown from './components/AppDropdown.vue';
import AppIcon from './components/AppIcon.vue';
import ThemeToggle from './components/ThemeToggle.vue';

// Only pages that exist; a new page adds its link here with the access it needs (null = everyone, 'owner' = the owner).
const NAV = [
    ['/', 'Home', 'home', null],
    ['/businesses', 'Businesses', 'building', 'owner'],
    ['/business', 'Business profile', 'building', ['settings', 'view']],
    ['/sale', 'New sale', 'zap', ['sales', 'edit']],
    ['/orders', 'Orders', 'send', ['orders', 'view']],
    ['/returns', 'Returns', 'arrow', ['orders', 'view']],
    ['/credit-notes', 'Credit notes', 'gift', ['orders', 'view']],
    ['/commissions', 'Commissions', 'shield', 'money'],
    ['/expenses', 'Expenses', 'layers', 'expenses'],
    ['/reports', 'Reports', 'grid', ['reports', 'view']],
    ['/products', 'Products', 'layers', ['products', 'view']],
    ['/stock', 'Stock', 'grid', ['stock', 'view']],
    ['/customers', 'Customers', 'user', ['customers', 'view']],
    ['/vendors', 'Vendors', 'cart', ['vendors', 'view']],
    ['/purchases', 'Purchases', 'upload', ['purchases', 'view']],
    ['/payments', 'Payments', 'key', ['payments', 'view']],
    ['/payment-links', 'Payment links', 'send', ['payments', 'view']],
    ['/employees', 'Employees', 'users', ['staff', 'view']],
    ['/settings', 'Settings', 'settings', null],
];

const route = useRoute();
const router = useRouter();
const person = ref(null);
const workplace = ref(null);
const error = ref('');
const isConfirmingAll = ref(false);
const isBusy = ref(false);


// The business in scope lives in ?business=, so a refresh or a shared link keeps it; default = the first one.
const currentBusiness = computed(() => {
    const list = businesses.value ?? [];

    return list.find((business) => String(business.business_id) === route.query.business) ?? list[0] ?? null;
});

const initials = computed(() => initialsOf(person.value?.name));
const isOwner = computed(() => workplace.value?.role === 'owner');

// The signed-in person's access in the business in scope (the owner holds everything).
const access = computed(() => {
    const id = currentBusiness.value?.business_id;

    return (workplace.value?.businesses ?? []).find((business) => business.business_id === id) ?? null;
});

/** The pages and buttons follow the same rule the API checks. */
function can(area, level) {
    return reaches(access.value, area, level);
}

/** Whether this person may open the page: the same rule the API applies to its calls. */
function mayOpen(rule) {
    if (rule === null) {
        return true;
    }
    if (rule === 'owner') {
        return isOwner.value;
    }
    if (rule === 'money') {
        return Boolean(access.value?.money);
    }
    if (rule === 'expenses') {
        return Boolean(access.value?.money) && can('expenses', 'view');
    }

    return can(...rule);
}

// The owner opens a business's profile from the Businesses list, so it has no menu entry of its own.
const nav = computed(() => NAV.filter(([path, , , rule]) => mayOpen(rule) && !(path === '/business' && isOwner.value)));

// A typed URL gets the same check as the menu.
const mayOpenPage = computed(() => {
    // A detail page opens from its list, so it shares that list's rule.
    const detailOf = { '/product': '/products', '/customer': '/customers', '/vendor': '/vendors', '/purchase': '/purchases', '/order': '/orders', '/return': '/returns', '/document': '/orders' };
    const path = detailOf[route.path] ?? route.path;
    const entry = NAV.find(([navPath]) => navPath === path);

    return entry === undefined || mayOpen(entry[3]);
});

provide('shell', { person, workplace, currentBusiness, isOwner, access, can });

/** Owner: the full business list; staff: only the businesses their access opens. */
async function loadWorkplace() {
    try {
        workplace.value = (await authApi('/v1/client/my-access')).data;
    } catch (failure) {
        // No workplace chosen, or access lost: the person picks again.
        if (failure.status === 403) {
            router.replace('/workplace');

            return;
        }
        error.value = failure.message;

        return;
    }

    if (!isOwner.value) {
        businesses.value = workplace.value.businesses;

        return;
    }

    try {
        if (!(await loadBusinesses()).length) {
            router.replace('/onboarding');
        }
    } catch (failure) {
        error.value = failure.message;
    }
}

onMounted(() => {
    authApi('/v1/auth/my-profile')
        .then((json) => (person.value = json.data))
        .catch((failure) => (error.value = failure.message));

    loadWorkplace();
});

// The mobile sidebar closes after every navigation.
watch(() => route.fullPath, () => document.body.classList.remove('nav-open'));
onBeforeUnmount(() => document.body.classList.remove('nav-open'));

function toggleNav() {
    document.body.classList.toggle('nav-open');
}

function switchBusiness(businessId) {
    router.push({ query: { ...route.query, business: String(businessId) } });
}

function keepBusiness() {
    return route.query.business ? { business: route.query.business } : {};
}

async function end(everywhere) {
    isBusy.value = true;
    // signOut clears the session even when the call fails; App.vue then shows /login.
    await signOut(everywhere).catch(() => {});
}
</script>

<template>
    <aside class="side">
        <div class="brand"><div class="brand-mark">B</div>BizDesk</div>
        <nav v-if="workplace" class="nav">
            <RouterLink
                v-for="[path, label, icon] in nav"
                :key="path"
                :to="{ path, query: keepBusiness() }"
                exact-active-class="active"
            >
                <AppIcon :name="icon" />{{ label }}
            </RouterLink>
        </nav>
    </aside>

    <header class="top">
        <button type="button" class="icon-btn menu-btn" aria-label="Menu" @click="toggleNav"><AppIcon name="menu" /></button>

        <AppDropdown v-if="currentBusiness" label="Switch business" trigger-class="biz-switch" menu-style="left:0;right:auto">
            <template #trigger>
                <AppIcon name="building" /><span>{{ currentBusiness.name }}</span><AppIcon name="chev" />
            </template>
            <button
                v-for="business in businesses"
                :key="business.business_id"
                type="button"
                @click="switchBusiness(business.business_id)"
            >
                <AppIcon name="building" />{{ business.name }}
                <AppIcon v-if="business.business_id === currentBusiness.business_id" name="check" />
            </button>
            <RouterLink v-if="isOwner" to="/onboarding?step=business"><AppIcon name="plus" />Add business</RouterLink>
        </AppDropdown>

        <div class="top-actions">
            <ThemeToggle />
            <AppDropdown label="Notifications" menu-style="width:300px">
                <template #trigger><AppIcon name="bell" /></template>
                <div style="padding: 6px 10px"><b>Notifications</b></div>
                <div class="muted" style="padding: 6px 10px 10px">No notifications yet.</div>
            </AppDropdown>
            <AppDropdown label="Account menu" trigger-class="icon-btn avatar-btn">
                <template #trigger><span class="avatar">{{ initials || '·' }}</span></template>
                <div style="padding: 8px 10px">
                    <b>{{ person?.name ?? '…' }}</b><br><small>{{ person?.email }}</small>
                </div>
                <RouterLink :to="{ path: '/settings', query: keepBusiness() }">
                    <AppIcon name="user" />My profile &amp; settings
                </RouterLink>
                <RouterLink to="/workplace"><AppIcon name="layers" />Switch workplace</RouterLink>
                <button type="button" :disabled="isBusy" @click="end(false)"><AppIcon name="logout" />Sign out</button>
                <button type="button" :disabled="isBusy" @click="isConfirmingAll = true">
                    <AppIcon name="shield" />Sign out of all devices
                </button>
            </AppDropdown>
        </div>
    </header>

    <main class="main">
        <AppAlert :message="error" />
        <template v-if="workplace">
            <RouterView v-if="mayOpenPage" />
            <div v-else class="alert info">
                <AppIcon name="lock" />
                <div class="grow">This page is not part of your access in {{ currentBusiness?.name ?? 'this business' }}.</div>
                <RouterLink class="btn sm" :to="{ path: '/', query: keepBusiness() }">Go home</RouterLink>
            </div>
        </template>
    </main>

    <div v-if="isConfirmingAll" class="modal-back" @click.self="isConfirmingAll = false">
        <div class="modal" role="dialog" aria-modal="true" aria-labelledby="confirm-title" style="width: min(420px, 100%)">
            <h2 id="confirm-title">Sign out of all devices?</h2>
            <p class="muted">Every phone, tablet and browser signed in to your account, this one too, has to sign in again.</p>
            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="isConfirmingAll = false">Cancel</button>
                <button type="button" class="btn danger" :disabled="isBusy" @click="end(true)">
                    {{ isBusy ? 'Signing out…' : 'Sign out everywhere' }}
                </button>
            </div>
        </div>
    </div>
</template>
