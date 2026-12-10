<script setup>
import { computed, inject, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { authApi } from '../api.js';
import AppAlert from '../components/AppAlert.vue';
import AppIcon from '../components/AppIcon.vue';
import ConfirmModal from '../components/ConfirmModal.vue';
import { formatMoney, useRequest } from '../request.js';

const METHODS = { cash: 'Cash', upi: 'UPI', card: 'Card', bank: 'Bank transfer', other: 'Other' };

const route = useRoute();
const router = useRouter();
const { currentBusiness, can } = inject('shell');
const { error, notice, fieldErrors, isBusy, send } = useRequest();

const rows = ref([]);
const totals = ref({ total: 0, tax: 0, expenses: 0, by_category: [] });
const nextBeforeId = ref(null);
const isLoading = ref(false);
const options = ref(null);
const editing = ref(null);
const deleting = ref(null);
const billFile = ref(null);
const form = reactive({});

const businessId = computed(() => currentBusiness.value?.business_id ?? null);
const base = computed(() => `/v1/client/businesses/${businessId.value}/expenses`);
const today = () => new Date().toISOString().slice(0, 10);

function setQuery(changes) {
    router.replace({ query: { ...route.query, ...changes } });
}

async function load(isMore = false) {
    if (!businessId.value) {
        return;
    }

    isLoading.value = true;
    const query = new URLSearchParams();
    const filters = { type: route.query.type, category: route.query.category, from: route.query.from, to: route.query.to, before_id: isMore ? nextBeforeId.value : null };
    for (const [key, value] of Object.entries(filters)) {
        if (value) {
            query.set(key, value);
        }
    }

    try {
        const json = await authApi(`${base.value}?${query}`);
        rows.value = isMore ? [...rows.value, ...json.data] : json.data;
        totals.value = json.meta?.totals ?? totals.value;
        nextBeforeId.value = json.meta?.next_before_id ?? null;
    } catch (failure) {
        error.value = failure.message;
    } finally {
        isLoading.value = false;
    }
}

async function openForm(expense = null) {
    options.value ??= (await authApi(`${base.value}/options`).catch((failure) => {
        error.value = failure.message;

        return null;
    }))?.data ?? null;
    if (!options.value) {
        return;
    }

    Object.assign(form, {
        expense_type: expense?.expense_type ?? 'business',
        expense_category: expense?.expense_category ?? '',
        vendor_party_id: expense?.vendor_party_id ?? '',
        employee_user_id: expense?.employee_user_id ?? '',
        amount: expense?.amount ?? '',
        tax_amount: expense?.tax_amount ?? '',
        expense_date: expense?.expense_date ?? today(),
        payment_method: expense?.payment_method ?? 'cash',
        remarks: expense?.remarks ?? '',
        remove_bill: false,
    });
    billFile.value = null;
    editing.value = expense ?? {};
}

async function save() {
    const body = new FormData();
    for (const [key, value] of Object.entries(form)) {
        if (key === 'remove_bill') {
            body.append(key, value ? '1' : '0');
        } else if (value !== '' && value !== null) {
            body.append(key, value);
        }
    }
    if (billFile.value) {
        body.append('bill', billFile.value);
    }

    const path = editing.value.expense_id ? `${base.value}/${editing.value.expense_id}` : base.value;
    const json = await send(path, { method: 'POST', body });
    if (json) {
        editing.value = null;
        await load();
        notice.value = json.message;
    }
}

async function remove() {
    const json = await send(`${base.value}/${deleting.value.expense_id}`, { method: 'DELETE' });
    deleting.value = null;
    if (json) {
        await load();
        notice.value = json.message;
    }
}

/** The bill comes from the API with the sign-in token, then opens as a local blob URL. */
async function openBill(expense) {
    try {
        const blob = await authApi(`${base.value}/${expense.expense_id}/bill`, { asBlob: true });
        window.open(URL.createObjectURL(blob), '_blank', 'noopener');
    } catch (failure) {
        error.value = failure.message;
    }
}

watch(() => [businessId.value, route.query.type, route.query.category, route.query.from, route.query.to], () => load(), { immediate: true });
</script>

<template>
    <div class="page-head">
        <div>
            <h1>Expenses</h1>
            <div class="sub">{{ currentBusiness?.name ?? '…' }} · rent, salary, freight and other running costs</div>
        </div>
        <div v-if="can('expenses', 'edit')" class="actions">
            <button type="button" class="btn primary" @click="openForm()"><AppIcon name="plus" /> Add expense</button>
        </div>
    </div>

    <AppAlert :message="error" />
    <div v-if="notice" class="alert ok"><AppIcon name="check" /><div class="grow">{{ notice }}</div></div>

    <div class="grid g mt" style="grid-template-columns: repeat(auto-fit, minmax(170px, 1fr))">
        <div class="card kpi">
            <div class="t-sub">Total</div>
            <b>{{ formatMoney(totals.total) }}</b>
            <div class="t-sub">{{ totals.expenses }} expenses</div>
        </div>
        <div class="card kpi">
            <div class="t-sub">GST paid</div>
            <b>{{ formatMoney(totals.tax) }}</b>
        </div>
        <div v-for="category in totals.by_category.slice(0, 3)" :key="category.category ?? 'none'" class="card kpi">
            <div class="t-sub">{{ category.category ?? 'No category' }}</div>
            <b>{{ formatMoney(category.total) }}</b>
        </div>
    </div>

    <div class="card flush mt">
        <div class="toolbar">
            <select :value="route.query.type ?? ''" aria-label="Type" style="width: auto" @change="setQuery({ type: $event.target.value || undefined })">
                <option value="">All types</option>
                <option value="stock">Stock</option>
                <option value="salary">Salary</option>
                <option value="business">Running the business</option>
                <option value="other">Other</option>
            </select>
            <select :value="route.query.category ?? ''" aria-label="Category" style="width: auto" @change="setQuery({ category: $event.target.value || undefined })">
                <option value="">All categories</option>
                <option v-for="category in totals.by_category.filter((row) => row.category)" :key="category.category" :value="category.category">{{ category.category }}</option>
            </select>
            <input :value="route.query.from ?? ''" type="date" aria-label="From" style="width: auto" @change="setQuery({ from: $event.target.value || undefined })">
            <input :value="route.query.to ?? ''" type="date" aria-label="To" style="width: auto" @change="setQuery({ to: $event.target.value || undefined })">
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Category</th>
                        <th>Type</th>
                        <th>Paid to</th>
                        <th>Method</th>
                        <th class="num">GST</th>
                        <th class="num">Amount</th>
                        <th />
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.expense_id">
                        <td>{{ row.expense_date }}</td>
                        <td>{{ row.expense_category ?? '—' }}<div v-if="row.remarks" class="t-sub">{{ row.remarks }}</div></td>
                        <td>{{ row.type_label }}</td>
                        <td>{{ row.vendor_name ?? row.employee_name ?? '—' }}</td>
                        <td>{{ METHODS[row.payment_method] }}</td>
                        <td class="num">{{ Number(row.tax_amount) ? formatMoney(row.tax_amount) : '—' }}</td>
                        <td class="num">{{ formatMoney(row.amount) }}</td>
                        <td class="row" style="justify-content: flex-end">
                            <button v-if="row.has_bill" type="button" class="btn sm ghost" @click="openBill(row)">Bill</button>
                            <button v-if="can('expenses', 'edit')" type="button" class="btn sm ghost" @click="openForm(row)">Edit</button>
                            <button v-if="can('expenses', 'approve')" type="button" class="btn sm ghost" @click="deleting = row">Delete</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="!isLoading && rows.length === 0 && !error" class="muted" style="padding: 16px">No expenses for this filter.</p>
        <div v-if="nextBeforeId" class="row" style="justify-content: center; padding: 12px">
            <button type="button" class="btn sm" :disabled="isLoading" @click="load(true)">{{ isLoading ? 'Loading…' : 'Show older' }}</button>
        </div>
    </div>

    <div v-if="editing" class="modal-back" @click.self="editing = null">
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="expense-title" style="width: min(520px, 100%)" novalidate @submit.prevent="save">
            <h2 id="expense-title">{{ editing.expense_id ? 'Change expense' : 'Add expense' }}</h2>
            <div class="grid g mt" style="grid-template-columns: 1fr 1fr">
                <div class="field">
                    <label for="expense-type">Type</label>
                    <select id="expense-type" v-model="form.expense_type">
                        <option v-for="(label, key) in options.types" :key="key" :value="key">{{ label }}</option>
                    </select>
                </div>
                <div :class="['field', { err: fieldErrors.expense_category }]">
                    <label for="expense-category">Category</label>
                    <input id="expense-category" v-model="form.expense_category" list="expense-categories" maxlength="50" placeholder="Rent, Freight…">
                    <datalist id="expense-categories">
                        <option v-for="category in options.categories" :key="category" :value="category" />
                    </datalist>
                </div>
                <div v-if="form.expense_type === 'salary'" :class="['field', { err: fieldErrors.employee_user_id }]" style="grid-column: 1 / -1">
                    <label for="expense-employee">Salary of</label>
                    <select id="expense-employee" v-model="form.employee_user_id">
                        <option value="">Pick…</option>
                        <option v-for="person in options.staff" :key="person.user_id" :value="person.user_id">{{ person.name }}</option>
                    </select>
                    <div v-if="fieldErrors.employee_user_id" class="hint">{{ fieldErrors.employee_user_id[0] }}</div>
                </div>
                <div v-else :class="['field', { err: fieldErrors.vendor_party_id }]" style="grid-column: 1 / -1">
                    <label for="expense-vendor">Paid to <span class="faint">(optional vendor)</span></label>
                    <select id="expense-vendor" v-model="form.vendor_party_id">
                        <option value="">—</option>
                        <option v-for="vendor in options.vendors" :key="vendor.party_id" :value="vendor.party_id">{{ vendor.name }}</option>
                    </select>
                </div>
                <div :class="['field', { err: fieldErrors.amount }]">
                    <label for="expense-amount">Amount (incl. GST)</label>
                    <input id="expense-amount" v-model="form.amount" type="number" min="0.01" step="0.01">
                    <div v-if="fieldErrors.amount" class="hint">{{ fieldErrors.amount[0] }}</div>
                </div>
                <div :class="['field', { err: fieldErrors.tax_amount }]">
                    <label for="expense-tax">GST in it <span class="faint">(optional)</span></label>
                    <input id="expense-tax" v-model="form.tax_amount" type="number" min="0" step="0.01">
                    <div v-if="fieldErrors.tax_amount" class="hint">{{ fieldErrors.tax_amount[0] }}</div>
                </div>
                <div :class="['field', { err: fieldErrors.expense_date }]">
                    <label for="expense-date">Date</label>
                    <input id="expense-date" v-model="form.expense_date" type="date" :max="today()">
                    <div v-if="fieldErrors.expense_date" class="hint">{{ fieldErrors.expense_date[0] }}</div>
                </div>
                <div class="field">
                    <label for="expense-method">Paid by</label>
                    <select id="expense-method" v-model="form.payment_method">
                        <option v-for="(label, key) in METHODS" :key="key" :value="key">{{ label }}</option>
                    </select>
                </div>
                <div class="field" style="grid-column: 1 / -1">
                    <label for="expense-remarks">Remarks <span class="faint">(optional)</span></label>
                    <input id="expense-remarks" v-model="form.remarks" maxlength="255">
                </div>
                <div :class="['field', { err: fieldErrors.bill }]" style="grid-column: 1 / -1">
                    <label for="expense-bill">Bill photo or PDF <span class="faint">(optional, 5 MB)</span></label>
                    <input id="expense-bill" type="file" accept="image/png,image/jpeg,image/webp,application/pdf" @change="billFile = $event.target.files[0] ?? null">
                    <label v-if="editing.has_bill && !billFile" class="row t-sub"><input v-model="form.remove_bill" type="checkbox"> Remove the saved bill</label>
                    <div v-if="fieldErrors.bill" class="hint">{{ fieldErrors.bill[0] }}</div>
                </div>
            </div>
            <div class="row mt" style="justify-content: flex-end">
                <button type="button" class="btn" :disabled="isBusy" @click="editing = null">Cancel</button>
                <button type="submit" class="btn primary" :disabled="isBusy">Save</button>
            </div>
        </form>
    </div>

    <ConfirmModal
        v-if="deleting"
        title="Delete this expense?"
        :text="`${formatMoney(deleting.amount)} on ${deleting.expense_date}. It is hidden from lists and totals; its history stays.`"
        action="Delete"
        :is-busy="isBusy"
        @confirm="remove"
        @cancel="deleting = null"
    />
</template>
