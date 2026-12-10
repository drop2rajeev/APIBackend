<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { authApi, setSession, signOut } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ThemeToggle from '../components/ThemeToggle.vue';

// "Where are you working today?": every sign-in works in one account (client) at a time.
const router = useRouter();
const workplaces = ref(null);
const person = ref(null);
const error = ref('');
const isBusy = ref(false);

const firstName = computed(() => person.value?.name?.split(' ')[0] ?? '');
const hasOwnAccount = computed(() => (workplaces.value ?? []).some((workplace) => workplace.is_owner));

onMounted(async () => {
    authApi('/v1/auth/my-profile').then((json) => (person.value = json.data)).catch(() => {});

    try {
        workplaces.value = (await authApi('/v1/auth/workplaces')).data;
    } catch (failure) {
        error.value = failure.message;

        return;
    }

    // Nowhere to work yet: set up one's own business.
    if (workplaces.value.length === 0) {
        router.replace('/onboarding');

        return;
    }

    // Exactly one place: no need to ask.
    if (workplaces.value.length === 1 && !workplaces.value[0].is_current) {
        open(workplaces.value[0].client_id, '/');
    }
});

/** A new token pair for the chosen account; a full reload so no page keeps the old account's data. */
async function open(clientId, path) {
    isBusy.value = true;
    error.value = '';

    try {
        const json = await authApi('/v1/auth/workplace', { method: 'POST', body: { client_id: clientId } });
        setSession(json.data);
        window.location.assign(path);
    } catch (failure) {
        error.value = failure.message;
        isBusy.value = false;
    }
}

function title(workplace) {
    return workplace.is_owner ? 'Your own account' : `${workplace.owner_name}'s account`;
}

function roleLine(business) {
    if (business.role === 'owner') {
        return 'Owner';
    }
    if (business.role === 'partner') {
        return 'Partner';
    }

    return `Department: ${business.department_name}`;
}

function signOutHere() {
    signOut().catch(() => {});
}
</script>

<template>
    <div class="choose">
        <div class="row between">
            <div class="brand" style="padding: 0"><div class="brand-mark">B</div>BizDesk</div>
            <div class="row">
                <ThemeToggle />
                <button type="button" class="btn sm ghost" @click="signOutHere"><AppIcon name="logout" />Sign out</button>
            </div>
        </div>

        <h1 class="mt" style="font-size: 26px; margin-top: 36px">
            Hi{{ firstName ? ` ${firstName}` : '' }}, where are you working today?
        </h1>
        <p class="muted">You can switch any time from the profile menu.</p>

        <AppAlert :message="error" />
        <div v-if="workplaces === null && !error" class="muted mt">Loading…</div>

        <button
            v-for="workplace in workplaces ?? []"
            :key="workplace.client_id"
            type="button"
            class="card biz-card"
            :disabled="isBusy"
            @click="open(workplace.client_id, '/')"
        >
            <div class="mark"><AppIcon :name="workplace.is_owner ? 'home' : 'building'" /></div>
            <div class="grow" style="flex: 1; text-align: left">
                <div class="t-main" style="font-size: 16px">{{ title(workplace) }}</div>
                <div v-for="business in workplace.businesses" :key="business.business_id" class="t-sub">
                    <b>{{ business.name }}</b> · {{ roleLine(business) }}
                </div>
            </div>
            <span v-if="workplace.is_current" class="badge brand">Current</span>
            <span class="btn primary">Open <AppIcon name="arrow" /></span>
        </button>

        <div v-if="workplaces && !hasOwnAccount" class="card biz-card add-own">
            <div class="mark"><AppIcon name="plus" /></div>
            <div class="grow" style="flex: 1">
                <div class="t-main">Start your own business</div>
                <div class="t-sub">Your own account with a free trial; your work for others stays as it is.</div>
            </div>
            <button type="button" class="btn" :disabled="isBusy" @click="open(null, '/onboarding')">Start</button>
        </div>
    </div>
</template>
