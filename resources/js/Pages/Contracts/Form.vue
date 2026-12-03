<script setup>
import { ref, computed, watch } from 'vue';
import { router, Link, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import FormErrorSummary from '@/Components/FormErrorSummary.vue';

/*
 * Contracts/Form.vue
 * ------------------------------------------------------------------
 * ONE shared page for Add + Edit, and for Customer + Supplier —
 * mirroring both this project's `mode` convention (see
 * TimeOfDeposits/Form.vue) and the controller's own `type` convention.
 *
 * Each contract has one or more Sales Orders (Customer) / Purchase
 * Orders (Supplier) under it. Each of those, in turn, has up to 5
 * fixed "execution phases" (percentage of the order's amount, a start
 * date, an end date, and a collection-days figure) — edited through a
 * per-row "Execution Details" modal, matching the old page's
 * x-modal.execution-percentage popup exactly rather than cramming 5
 * phases worth of fields into the visible table.
 */

const props = defineProps({
    company: Object,
    type: String, // 'Customer' | 'Supplier'
    mode: String, // 'create' | 'edit'
    formTitle: String,
    clients: Array, // [{id, name}]
    currencies: Object, // {code: label}
    salesOrderOrPurchaseOrderInformationText: String,
    collectionOrPaymentDaysText: String,
    salesOrderOrPurchaseNumberText: String, // e.g. "Sales Order Number"
    salesOrderOrPurchaseNoText: String, // 'so_number' | 'po_number'
    salesOrderOrPurchaseOrderRelationName: String, // 'salesOrders' | 'purchasesOrders'
    model: Object, // null in create mode
    submitUrl: String,
    backUrl: String,
    generateCodeUrl: String,
});

const page = usePage();
const isEdit = props.mode === 'edit';

function emptyPhase() {
    return { percentage: 0, start_date: '', end_date: '', collection_days: 0 };
}
function emptyOrder() {
    return { id: 0, number: '', amount: 0, phases: Array.from({ length: 5 }, emptyPhase) };
}

const form = ref({
    name: props.model?.name ?? '',
    code: props.model?.code ?? '',
    partner_id: props.model?.partner_id ?? '',
    start_date: props.model?.start_date ?? '',
    end_date: props.model?.end_date ?? '',
    amount: props.model?.amount ?? 0,
    is_monthly_executed: Boolean(props.model?.is_monthly_executed ?? false),
    currency: props.model?.currency ?? 'EGP',
    exchange_rate: props.model?.exchange_rate ?? 1,
});

const orders = ref(
    props.model?.orders?.length
        ? props.model.orders.map(o => ({
            id: o.id,
            number: o.number,
            amount: o.amount,
            phases: o.phases.map(p => ({ ...p })),
        }))
        : [emptyOrder()]
);

function addOrderRow() {
    orders.value.push(emptyOrder());
}
function removeOrderRow(index) {
    if (orders.value.length === 1) return; // matches old repeater's isFirstItemUndeletable
    orders.value.splice(index, 1);
}

/* Orders total, shown next to Contract Amount so the required
   "totals must match" rule (TwoNumericsAreEqual, enforced server-side
   in StoreContractRequest) is visible before submitting, not just
   after a failed save. */
const ordersTotal = computed(() =>
    orders.value.reduce((sum, o) => sum + (Number(o.amount) || 0), 0)
);
const totalsMismatch = computed(() =>
    !form.value.is_monthly_executed &&
    Math.round(ordersTotal.value * 100) !== Math.round((Number(form.value.amount) || 0) * 100)
);

/* ── Monthly-executed contracts ───────────────────────────────────
   The contract value is spread evenly across the months of its own
   period instead of hanging off Sales/Purchase Orders, so the whole
   Orders section is meaningless here and is hidden. The cash flow
   report reads the same flag and pays out one slice per month rather
   than the entire remainder on a single collection date.
   See App\Support\Contracts\MonthlyExecutionSchedule. */
const isMonthlyExecuted = computed(() => Boolean(form.value.is_monthly_executed));

/* Inclusive month count over the contract period — 2026-01-01 to
   2026-12-31 is 12 months, not 11. Mirrors the PHP schedule so the
   figure previewed here is the one the report will use. */
const contractMonths = computed(() => {
    const from = form.value.start_date;
    const to = form.value.end_date;
    if (!from || !to) return 0;
    const start = new Date(from);
    const end = new Date(to);
    if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime()) || end < start) return 0;
    return (end.getFullYear() - start.getFullYear()) * 12 + (end.getMonth() - start.getMonth()) + 1;
});

const monthlyAmount = computed(() => {
    const months = contractMonths.value;
    if (!months) return 0;
    return (Number(form.value.amount) || 0) / months;
});

/* Partner options stay alphabetical (A before B). New partners are
   created from Partners settings, not from this form. */
const localClients = computed(() =>
    [...(props.clients || [])].sort((a, b) =>
        String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' })
    )
);

/* ── Auto-generate Contract Code ──────────────────────────────────
   Mirrors the old .regenerate-code-ajax handler — fires when either
   Partner or Start Date changes, create mode only (an existing
   contract's code is never regenerated once saved, matching the old
   readonly-on-edit code field). */
async function regenerateCode() {
    if (isEdit || !form.value.partner_id || !form.value.start_date) return;
    const { data } = await window.axios.get(props.generateCodeUrl, {
        params: { partnerId: form.value.partner_id, startDate: form.value.start_date },
    });
    form.value.code = data.code;
}
watch(() => [form.value.partner_id, form.value.start_date], regenerateCode);

/* ── Execution Details modal (per order row) ─────────────────────
   Amount per phase is always derived, never typed directly —
   percentage% of that order's own amount — matching the old page's
   readonly .amount-js field exactly. */
const executionModalIndex = ref(null);
function openExecutionModal(index) { executionModalIndex.value = index; }
function closeExecutionModal() { executionModalIndex.value = null; }
function phaseAmount(order, phase) {
    const pct = Number(phase.percentage) || 0;
    return ((pct / 100) * (Number(order.amount) || 0)).toFixed(2);
}
function totalPhasePercentage(order) {
    return order.phases.reduce((sum, p) => sum + (Number(p.percentage) || 0), 0);
}

/* ── Error display ────────────────────────────────────────────── */
function errorFor(field) {
    return page.props.errors?.[field] ?? null;
}

/* ── Submit ───────────────────────────────────────────────────── */
const submitting = ref(false);
function submit() {
    submitting.value = true;
    const ordersPayload = orders.value.map(o => {
        const row = {
            id: o.id || 0,
            amount: o.amount,
            [props.salesOrderOrPurchaseNoText]: o.number,
        };
        o.phases.forEach((p, i) => {
            const n = i + 1;
            row[`execution_percentage_${n}`] = p.percentage;
            row[`start_date_${n}`] = p.start_date;
            row[`end_date_${n}`] = p.end_date;
            row[`collection_days_${n}`] = p.collection_days;
        });
        return row;
    });

    const payload = {
        ...form.value,
        company_id: props.company.id,
        model_type: props.type,
    };

    /* A monthly-executed contract has no orders. Omitting the key
       entirely (rather than sending an empty array) leaves any orders
       an existing contract already had untouched in the database, so
       unticking the box restores them instead of losing them. */
    if (!isMonthlyExecuted.value) {
        payload[props.salesOrderOrPurchaseOrderRelationName] = ordersPayload;
    }

    if (isEdit) {
        router.put(props.submitUrl, payload, { onFinish: () => { submitting.value = false; } });
    } else {
        router.post(props.submitUrl, payload, { onFinish: () => { submitting.value = false; } });
    }
}
</script>

<template>
    <AppLayout>
        <div class="p-6">
            <div class="flex items-center gap-3 mb-1">
                <Link :href="backUrl" class="cvr-btn-secondary inline-flex items-center gap-1 px-3 py-1.5 rounded border text-sm">
                    {{ $t('← Back to') }} {{ type }} {{ $t('Contracts') }}
                </Link>
            </div>
            <h1 class="text-xl font-semibold cvr-text-primary mb-6">{{ formTitle }}</h1>

            <FormErrorSummary />

            <form @submit.prevent="submit" class="space-y-6">
                <!-- Contract Information -->
                <div class="cvr-card">
                    <h2 class="text-sm font-semibold cvr-text-secondary uppercase tracking-wide mb-4">{{ $t('Contract Information') }}</h2>

                    <div class="cvr-form-grid-3">
                        <div>
                            <label class="cvr-form-label">{{ $t('Name') }} *</label>
                            <input v-model="form.name" type="text" class="cvr-input w-full px-3 py-2 rounded" />
                            <p v-if="errorFor('name')" class="text-xs mt-1 cvr-num-red">{{ errorFor('name') }}</p>
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('Code') }} *</label>
                            <input v-model="form.code" type="text" :readonly="isEdit" class="cvr-input w-full px-3 py-2 rounded" :class="{ 'opacity-70': isEdit }" />
                            <p v-if="errorFor('code')" class="text-xs mt-1 cvr-num-red">{{ errorFor('code') }}</p>
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('Partner Name') }} *</label>
                            <select v-model="form.partner_id" class="cvr-input w-full px-3 py-2 rounded">
                                <option value="">{{ $t('Select...') }}</option>
                                <option v-for="c in localClients" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                            <p v-if="errorFor('partner_id')" class="text-xs mt-1 cvr-num-red">{{ errorFor('partner_id') }}</p>
                        </div>

                        <div>
                            <label class="cvr-form-label">{{ $t('Start Date') }} *</label>
                            <input v-model="form.start_date" type="date" class="cvr-input w-full px-3 py-2 rounded" />
                            <p v-if="errorFor('start_date')" class="text-xs mt-1 cvr-num-red">{{ errorFor('start_date') }}</p>
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('End Date') }} *</label>
                            <input v-model="form.end_date" type="date" class="cvr-input w-full px-3 py-2 rounded" />
                            <p v-if="errorFor('end_date')" class="text-xs mt-1 cvr-num-red">{{ errorFor('end_date') }}</p>
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('Amount') }} *</label>
                            <input v-model="form.amount" type="number" step="0.01" class="cvr-input w-full px-3 py-2 rounded" />
                            <p v-if="errorFor('amount')" class="text-xs mt-1 cvr-num-red">{{ errorFor('amount') }}</p>
                        </div>

                        <div>
                            <label class="cvr-form-label">{{ $t('Currency') }} *</label>
                            <select v-model="form.currency" class="cvr-input w-full px-3 py-2 rounded">
                                <option v-for="(label, code) in currencies" :key="code" :value="code">{{ label }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('Exchange Rate') }} *</label>
                            <input v-model="form.exchange_rate" type="number" step="0.0001" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                    </div>

                    <!-- Monthly execution -->
                    <div class="mt-4 pt-4 border-t cvr-border">
                        <label class="flex items-start gap-2 cursor-pointer">
                            <input v-model="form.is_monthly_executed" type="checkbox" class="mt-0.5" />
                            <span>
                                <span class="text-sm cvr-text-primary">{{ $t('Monthly Executed') }}</span>
                                <span class="block text-xs cvr-text-muted mt-0.5">
                                    {{ $t('The contract value is executed evenly across its own period instead of through') }}
                                    {{ salesOrderOrPurchaseNumberText }}{{ $t('s. The cash flow report pays out one slice per remaining month rather than the whole remainder on a single collection date.') }}
                                </span>
                            </span>
                        </label>

                        <p v-if="isMonthlyExecuted && contractMonths" class="text-xs cvr-num-green mt-2 ms-6">
                            <!-- ⚠️ كان بيلزق "s" على "month" للجمع ، و ده بيطلع
                                 "شهرs" في العربي . جملة واحدة مترجمة بالعدد
                                 جواها بتشتغل صح في اللغتين -->
                            {{ $t(':count months', { count: contractMonths }) }} ·
                            {{ monthlyAmount.toFixed(2) }} {{ form.currency }} {{ $t('per month') }}
                        </p>
                        <p v-else-if="isMonthlyExecuted" class="text-xs cvr-num-amber mt-2 ms-6">
                            {{ $t('Set a Start Date and an End Date to see the monthly amount.') }}
                        </p>
                    </div>
                </div>

                <!-- Sales/Purchase Orders — not applicable to a monthly-executed contract -->
                <div v-if="!isMonthlyExecuted" class="cvr-card">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-sm font-semibold cvr-text-secondary uppercase tracking-wide">{{ salesOrderOrPurchaseOrderInformationText }}</h2>
                        <p class="text-xs" :class="totalsMismatch ? 'cvr-num-red' : 'cvr-num-green'">
                            {{ $t('Orders Total:') }} {{ ordersTotal.toFixed(2) }} {{ $t('/ Contract Amount:') }} {{ Number(form.amount || 0).toFixed(2) }}
                        </p>
                    </div>

                    <table class="min-w-full text-sm mb-3">
                        <thead class="cvr-table-head">
                            <tr>
                                <th class="px-3 py-2 text-start">{{ salesOrderOrPurchaseNumberText }}</th>
                                <th class="px-3 py-2 text-start">{{ $t('Amount') }}</th>
                                <th class="px-3 py-2 text-start">{{ $t('Execution Details') }}</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(order, index) in orders" :key="index" class="cvr-table-row">
                                <td class="px-3 py-2">
                                    <input v-model="order.number" type="text" class="cvr-input w-full px-2 py-1.5 rounded" />
                                </td>
                                <td class="px-3 py-2">
                                    <input v-model="order.amount" type="number" step="0.01" class="cvr-input w-full px-2 py-1.5 rounded" />
                                </td>
                                <td class="px-3 py-2">
                                    <button type="button" @click="openExecutionModal(index)" class="cvr-btn-secondary px-2 py-1.5 rounded border text-xs">
                                        {{ $t('Insert Execution Details') }}
                                    </button>
                                </td>
                                <td class="px-3 py-2">
                                    <button type="button" @click="removeOrderRow(index)" class="cvr-btn-danger px-2 py-1 rounded border text-xs">✕</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <button type="button" @click="addOrderRow" class="cvr-btn-secondary px-3 py-1.5 rounded border text-xs">
                        {{ $t('+ Add') }} {{ salesOrderOrPurchaseNumberText }}
                    </button>
                </div>

                <div class="flex justify-end gap-2">
                    <Link :href="backUrl" class="cvr-btn-secondary px-4 py-2 rounded border">{{ $t('Cancel') }}</Link>
                    <button type="submit" :disabled="submitting" class="cvr-btn-primary px-4 py-2 rounded">
                        {{ submitting ? $t('Saving...') : $t('Save') }}
                    </button>
                </div>
            </form>

            <!-- Execution Details modal (per order row) -->
            <div v-if="executionModalIndex !== null" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-5xl max-h-[85vh] overflow-y-auto">
                    <div class="flex items-center justify-between mb-1">
                        <h2 class="text-lg font-medium cvr-text-primary">
                            {{ $t('Execution Details —') }} {{ orders[executionModalIndex].number || $t('(unnamed order)') }}
                        </h2>
                        <button @click="closeExecutionModal" class="cvr-btn-secondary px-2 py-1 rounded border text-xs">✕</button>
                    </div>
                    <p class="text-xs mb-4" :class="totalPhasePercentage(orders[executionModalIndex]) > 100 ? 'cvr-num-red' : 'cvr-text-muted'">
                        {{ $t('Total across the 5 phases:') }} {{ totalPhasePercentage(orders[executionModalIndex]) }}{{ $t('% (must not exceed 100%)') }}
                    </p>

                    <table class="min-w-full text-xs">
                        <thead class="cvr-table-head">
                            <tr>
                                <th class="px-2 py-2 text-start">{{ $t('Execution %') }}</th>
                                <th class="px-2 py-2 text-start">{{ $t('Amount') }}</th>
                                <th class="px-2 py-2 text-start">{{ $t('Start Date') }}</th>
                                <th class="px-2 py-2 text-start">{{ $t('End Date') }}</th>
                                <th class="px-2 py-2 text-start">{{ collectionOrPaymentDaysText }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(phase, pIndex) in orders[executionModalIndex].phases" :key="pIndex" class="cvr-table-row">
                                <td class="px-2 py-2">
                                    <input v-model="phase.percentage" type="number" step="0.1" class="cvr-input w-24 px-2 py-1.5 rounded" />
                                </td>
                                <td class="px-2 py-2 cvr-num">
                                    {{ phaseAmount(orders[executionModalIndex], phase) }}
                                </td>
                                <td class="px-2 py-2">
                                    <input v-model="phase.start_date" type="date" :min="form.start_date" :max="form.end_date" class="cvr-input px-2 py-1.5 rounded" />
                                </td>
                                <td class="px-2 py-2">
                                    <input v-model="phase.end_date" type="date" :min="form.start_date" :max="form.end_date" class="cvr-input px-2 py-1.5 rounded" />
                                </td>
                                <td class="px-2 py-2">
                                    <input v-model="phase.collection_days" type="number" step="1" class="cvr-input w-24 px-2 py-1.5 rounded" />
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <div class="flex justify-end mt-4">
                        <button @click="closeExecutionModal" class="cvr-btn-primary px-3 py-1.5 rounded">{{ $t('Save') }}</button>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
