<script setup>
import { computed, inject, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AppAlert from '../components/AppAlert.vue';
import { useRequest } from '../request.js';

// A printed document (invoice or credit note): the server fills the template; it is shown in a frame where no script can run.
const KINDS = {
    invoice: ['invoices', 'Invoice'],
    'credit-note': ['credit-notes', 'Credit note'],
};

const route = useRoute();
const router = useRouter();
const { currentBusiness } = inject('shell');
const { error, send } = useRequest();

const html = ref('');
const frame = ref(null);

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const kind = computed(() => KINDS[route.query.type] ?? KINDS.invoice);

// A white A4 sheet whatever the app theme; the print dialog takes only the sheet.
const page = computed(() => `<!DOCTYPE html><html><head><meta charset="utf-8"><style>
    body { margin: 0; background: #fff; }
    .sheet { max-width: 210mm; margin: 0 auto; padding: 12mm; box-sizing: border-box; }
    @page { size: A4; margin: 8mm; }
    @media print { .sheet { padding: 0; } }
</style></head><body><div class="sheet">${html.value}</div></body></html>`);

async function load() {
    if (!businessId.value || !route.query.id) {
        return;
    }

    const json = await send(`/v1/client/businesses/${businessId.value}/${kind.value[0]}/${route.query.id}/document`);
    html.value = json?.data.html ?? '';
}

function print() {
    frame.value?.contentWindow?.print();
}

watch(() => [businessId.value, route.query.type, route.query.id], load, { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <div class="crumbs">
                <a href="#" @click.prevent="router.back()">Back</a>
            </div>
            <h1>{{ kind[1] }}</h1>
        </div>
        <div class="actions">
            <button type="button" class="btn primary" :disabled="!html" @click="print">Print / Save as PDF</button>
        </div>
    </div>

    <AppAlert :message="error" />

    <!-- allow-same-origin lets this page call print(); without allow-scripts nothing inside the template can run. -->
    <iframe
        v-if="html"
        ref="frame"
        :srcdoc="page"
        sandbox="allow-same-origin allow-modals"
        title="Document preview"
        style="width: 100%; height: 80vh; border: 1px solid var(--line); border-radius: 8px; background: #fff"
    />
</template>
