<script setup>
import { onMounted, ref } from 'vue';
import { authApi, signOut } from '../api.js';
import { formatDate } from '../businesses.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import AuthLayout from '../components/AuthLayout.vue';

const invites = ref(null);
const error = ref('');
const notice = ref('');
const isBusy = ref(false);

onMounted(async () => {
    try {
        const json = await authApi('/v1/client/invites');
        invites.value = json.data;
    } catch (failure) {
        error.value = failure.message;
    }
});

async function accept(invite) {
    isBusy.value = true;
    error.value = '';
    notice.value = '';

    try {
        const json = await authApi(`/v1/client/invites/${invite.employee_id}/accept`, { method: 'POST' });
        invites.value = json.data;
        notice.value = `You joined ${invite.business_name}.`;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isBusy.value = false;
    }
}

function roleText(invite) {
    return invite.role === 'partner' ? 'a partner' : 'an employee';
}

function signInAgain() {
    signOut().catch(() => {});
}
</script>

<template>
    <AuthLayout>
        <template #hero>
            <h1>You've been <span class="gradient-text">invited.</span></h1>
            <p class="muted mt">
                One login works for every business you join. Accept with the email the invite was sent to.
            </p>
        </template>

        <h2>Your invites</h2>
        <AppAlert :message="error" />
        <AppAlert type="ok" :message="notice" />

        <div v-if="invites === null && !error" class="muted mt">Loading…</div>

        <div v-else-if="invites?.length" class="list mt">
            <div v-for="invite in invites" :key="invite.employee_id" class="list-item">
                <AppIcon name="building" />
                <div class="grow">
                    <div class="t-main">{{ invite.business_name }}</div>
                    <div class="t-sub">As {{ roleText(invite) }} · until {{ formatDate(invite.invite_expires_at) }}</div>
                </div>
                <button type="button" class="btn primary sm" :disabled="isBusy" @click="accept(invite)">
                    Accept
                </button>
            </div>
        </div>

        <p v-else-if="invites" class="muted mt">
            No pending invites for this email. Check you signed in with the invited email,
            or ask the business to send it again.
        </p>

        <div class="row mt">
            <RouterLink class="btn" to="/workplace">Choose where to work</RouterLink>
            <button type="button" class="btn ghost" @click="signInAgain">Sign in with another email</button>
        </div>
    </AuthLayout>
</template>
