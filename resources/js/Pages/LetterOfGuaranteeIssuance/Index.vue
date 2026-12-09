<script setup>
import { ref, computed, watch } from 'vue';
import { router, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import RecordLogButton from '@/Components/RecordLogButton.vue';
import ReviewButton from '@/Components/ReviewButton.vue';

const props = defineProps({
    canReview: { type: Boolean, default: false },
    reviewFilter: { type: String, default: '' },
    /* Link to this screen's written guide — see App\Support\Instructions\PageInstructions. */
    instructionsUrl: String,
    company: Object,
    activeLgType: String,
    filterDates: Object,
    lgTypes: Object,     // { 'bid-bond': 'Bid Bond', ... }
    createUrls: Object,  // { 'lg-facility': url, 'against-cd': url, ... }
    // { canCreate, canUpdate, canDelete, canCancel, canRenew, canImport }
    // This page previously had no permission gating at all.
    permissions: { type: Object, default: () => ({}) },
    tabDataUrl: String,
    tabs: Object,        // { 'bid-bond': { current_page, last_page, total, loaded, rows: [...] }, ... }
    navUrls: Object,
});

/* فلتر حالة المراجعة — بيتبعت مع باراميترات التاب عشان
   الـ AJAX يجيب الصفوف المفلترة من السيرفر */
const reviewState = ref(props.reviewFilter || '');

/*
 * ✅ PERFORMANCE FIX — only the active tab is ever queried on initial
 * load (see LetterOfGuaranteeIssuanceController::index()). The other
 * 3 tabs arrive as `loaded: false` placeholders and only get their
 * real data the first time the user actually clicks into them, via a
 * lightweight JSON fetch — not a full Inertia page reload. Once a tab
 * has been loaded, switching back to it is instant, no re-fetch.
 */
const tabsData = ref({ ...props.tabs });
const activeTab = ref(props.activeLgType);
const currentTab = computed(() => tabsData.value[activeTab.value] || { rows: [], current_page: 1, last_page: 1, total: 0, loaded: false });
const tabLoading = ref(false);

/**
 * ⚠️ REAL BUG FIXED HERE (2026-07-25, confirmed with project owner):
 * `tabsData` above was only ever initialized from `props.tabs` once,
 * at setup(). Actions like Cancel and Back To Running redirect back to
 * this same page with fresh props via `router.post(...)`, but an
 * Inertia visit to the *same* page component does not re-run setup() —
 * it just updates `props` reactively. That one-time snapshot never
 * picked up the new status, so the row kept showing its old status
 * until a full manual browser reload re-ran setup() from scratch.
 * This watcher re-syncs local state on every fresh visit instead.
 * Already-loaded tabs are preserved if the fresh response only sent a
 * `loaded:false` placeholder for them (the controller only re-queries
 * the active tab — see the note above).
 */
watch(() => props.tabs, (newTabs) => {
    for (const [type, data] of Object.entries(newTabs || {})) {
        if (data?.loaded || !tabsData.value[type]?.loaded) {
            tabsData.value[type] = data;
        }
    }
});
watch(() => props.activeLgType, (type) => {
    if (type) activeTab.value = type;
});

/* ── Filter state ──────────────────────────────────────────────────
   Every tabData() request must carry the *whole* filter set, not just
   the one field that changed: the endpoint is stateless, so anything
   omitted silently falls back to the 60-month default expiry window
   (renewal_date) and an empty search. Active search (Transaction Name /
   LG Code / Customer Name) skips that window and scans all records. Paging used to
   send only `page` and searching only `field`/`value`, which is why
   each action reset the other. ------------------------------------- */
const searchField = ref('transaction_name');
const searchValue = ref('');

function tabParams(type, extra) {
    const dates = props.filterDates?.[type] || {};
    const params = new URLSearchParams();
    const all = {
        review: reviewState.value,
        type,
        startDate: dates.startDate,
        endDate: dates.endDate,
        field: searchField.value,
        value: searchValue.value,
        ...extra,
    };
    // Blank values must be dropped, not sent empty: the backend feeds
    // startDate/endDate straight into whereBetween().
    for (const [key, value] of Object.entries(all)) {
        if (value !== null && value !== undefined && value !== '') {
            params.append(key, value);
        }
    }
    return params;
}

async function fetchTab(type, extra = {}) {
    tabLoading.value = true;
    try {
        const res = await fetch(`${props.tabDataUrl}?${tabParams(type, extra).toString()}`, { headers: { Accept: 'application/json' } });
        tabsData.value[type] = await res.json();
    } finally {
        tabLoading.value = false;
    }
}

function switchTab(type) {
    activeTab.value = type;
    if (!tabsData.value[type]?.loaded) {
        fetchTab(type);
    }
}

function goToPage(page) {
    if (page < 1 || page > currentTab.value.last_page || page === currentTab.value.current_page) return;
    fetchTab(activeTab.value, { page });
}

/* Windowed page numbers — the bar used to render one button per page,
   so a company with a few thousand LGs got a few hundred buttons. */
const pageWindow = computed(() => {
    const { current_page: current, last_page: last } = currentTab.value;
    if (last <= 1) return [];

    const pages = new Set([1, last]);
    for (let p = current - 2; p <= current + 2; p++) {
        if (p >= 1 && p <= last) pages.add(p);
    }

    const sorted = [...pages].sort((a, b) => a - b);
    return sorted.flatMap((page, i) => {
        const previous = sorted[i - 1];
        return previous && page - previous > 1 ? ['gap', page] : [page];
    });
});

const rowOffset = computed(() => (currentTab.value.current_page - 1) * (currentTab.value.per_page || 0));

/* ── Search — a lightweight fetch against the active tab only, not a
   full page reload (matches the original's server-side search on
   Transaction Name / LG Code / dates). Resets to page 1, and the term
   is carried by tabParams() from here on. ───────────────────────── */
function applySearch() {
    fetchTab(activeTab.value, { page: 1 });
}

/* ── Cancel modal ─────────────────────────────────────────────── */
const cancelTarget = ref(null);
const cancelForm = ref({ cancellation_date: '' });
function openCancel(row) {
    cancelTarget.value = row;
    cancelForm.value = { cancellation_date: row.renewal_date || '' };
}
// Kept apart from cancelTarget: closing and opening the modal again must not turn Confirm back on.
const cancelling = ref(false);
function submitCancel() {
    if (cancelling.value) return;
    cancelling.value = true;
    router.post(cancelTarget.value.cancel_url, cancelForm.value, { onFinish: () => { cancelling.value = false; cancelTarget.value = null; } });
}

/* ── Cancellation date (read-only, cancelled rows) ──────────── */
const cancellationDateTarget = ref(null);
function openCancellationDate(row) { cancellationDateTarget.value = row; }

/* ── Back To Running modal ───────────────────────────────────── */
const backToRunningTarget = ref(null);
function openBackToRunning(row) { backToRunningTarget.value = row; }
const backingToRunning = ref(false);
function submitBackToRunning() {
    if (backingToRunning.value) return;
    backingToRunning.value = true;
    router.post(backToRunningTarget.value.back_to_running_url, {}, { onFinish: () => { backingToRunning.value = false; backToRunningTarget.value = null; } });
}

/* ── Advanced Payment modal — only for Advanced Payment LG type ── */
const advancedPaymentTarget = ref(null);
const newAdvancedPaymentForm = ref({ date: '', amount: 0 });
function openAdvancedPayment(row) {
    advancedPaymentTarget.value = row;
    newAdvancedPaymentForm.value = { date: new Date().toISOString().split('T')[0], amount: 0 };
}
function submitNewAdvancedPayment() {
    router.post(advancedPaymentTarget.value.apply_advanced_payment_url, newAdvancedPaymentForm.value, {
        onFinish: () => { advancedPaymentTarget.value = null; },
    });
}

const editAdvancedPaymentTarget = ref(null);
const editAdvancedPaymentForm = ref({ decrease_date: '', amount_to_be_decreased: 0 });
function openEditAdvancedPayment(history) {
    editAdvancedPaymentTarget.value = history;
    editAdvancedPaymentForm.value = { decrease_date: history.date, amount_to_be_decreased: history.amount };
}
function submitEditAdvancedPayment() {
    router.post(editAdvancedPaymentTarget.value.edit_url, editAdvancedPaymentForm.value, {
        onFinish: () => { editAdvancedPaymentTarget.value = null; },
    });
}

/*
 * ⚠️ The original delete-advanced-payment route is registered as a
 * GET request (a link inside a form in the old Blade version, not a
 * real form submission) — an existing quirk, not something introduced
 * here. router.get() matches that registered method exactly.
 */
const deleteAdvancedPaymentTarget = ref(null);
function confirmDeleteAdvancedPayment(history) { deleteAdvancedPaymentTarget.value = history; }
const deletingAdvancedPayment = ref(false);
function destroyAdvancedPayment() {
    if (deletingAdvancedPayment.value) return;
    deletingAdvancedPayment.value = true;
    router.delete(deleteAdvancedPaymentTarget.value.delete_url, { onFinish: () => { deletingAdvancedPayment.value = false; deleteAdvancedPaymentTarget.value = null; } });
}

/* ── Delete confirmation ──────────────────────────────────────── */
const deleteTarget = ref(null);
function confirmDelete(row) { deleteTarget.value = row; }
const deletingRow = ref(false);
function destroyRow() {
    if (deletingRow.value) return;
    deletingRow.value = true;
    router.delete(deleteTarget.value.delete_url, { onFinish: () => { deletingRow.value = false; deleteTarget.value = null; } });
}

/* ── User Comment / Odoo References — simple read-only popovers ── */
const commentTarget = ref(null);
const odooTarget = ref(null);
const odooErrorTarget = ref(null);
</script>

<template>
    <AppLayout :nav-urls="navUrls">
        <div class="px-6 pt-4">
            <Link v-if="instructionsUrl" :href="instructionsUrl" class="cvr-btn-secondary inline-flex items-center gap-1 px-3 py-1.5 rounded border text-sm">
                {{ $t('📖 Instructions') }}
            </Link>
        </div>
        <div class="p-6">
            <h1 class="text-xl font-semibold cvr-text-primary mb-1">{{ $t('LG Issuance') }}</h1>
            <p class="text-sm cvr-text-blue mb-6">{{ $t('Letters Of Guarantee issued across all financial institutions') }}</p>

            <!-- Tabs -->
            <div class="flex items-center justify-between mb-4 flex-wrap gap-3">
                <div class="flex items-center gap-1 flex-wrap">
                    <button
                        v-for="(label, type) in lgTypes"
                        :key="type"
                        @click="switchTab(type)"
                        class="cvr-filter-pill"
                        :class="{ 'cvr-filter-pill-active': activeTab === type }"
                    >
                        {{ label }}
                    </button>
                </div>
                <div class="flex items-center gap-2">
                    <Link v-if="permissions.canCreate" :href="createUrls['lg-facility']" class="cvr-btn-copper px-3 py-1.5 rounded text-sm">{{ $t('+ Via LG Facility') }}</Link>
                    <Link v-if="permissions.canCreate" :href="createUrls['against-cd']" class="cvr-btn-secondary px-3 py-1.5 rounded border text-sm">{{ $t('+ Against CD') }}</Link>
                    <Link v-if="permissions.canCreate" :href="createUrls['against-td']" class="cvr-btn-secondary px-3 py-1.5 rounded border text-sm">{{ $t('+ Against TD') }}</Link>
                    <Link v-if="permissions.canCreate" :href="createUrls['hundred-percentage-cash-cover']" class="cvr-btn-secondary px-3 py-1.5 rounded border text-sm">{{ $t('+ 100% Cash Cover') }}</Link>
                </div>
            </div>

            <!-- Search -->
            <div class="flex flex-wrap items-end gap-3 mb-4">
                <div>
                    <label class="cvr-form-label">{{ $t('Search By') }}</label>
                    <select v-model="searchField" class="cvr-input px-3 py-2 rounded">
                        <option value="serial">{{ $t('Serial') }}</option>
                        <option value="transaction_name">{{ $t('Transaction Name') }}</option>
                        <option value="lg_code">{{ $t('LG Code') }}</option>
                        <!-- The list's own "Beneficiary" column — searched by the
                             name the user is reading on screen. -->
                        <option value="customer_name">{{ $t('Customer Name') }}</option>
                    </select>
                </div>
                <div class="cvr-search-bar flex items-center gap-2 px-3 py-1.5 w-64">
                    <span class="cvr-text-muted text-sm">🔍</span>
                    <input v-model="searchValue" @keyup.enter="applySearch" type="text" :placeholder="$t('Search...')" class="bg-transparent outline-none text-sm w-full cvr-text-primary" />
                </div>
                <!-- فلتر حالة المراجعة -->
                <select v-model="reviewState" @change="applySearch" class="cvr-input px-3 py-2 rounded text-sm">
                    <option value="">{{ $t('Review state') }}: {{ $t('All') }}</option>
                    <option value="reviewed">{{ $t('Reviewed') }}</option>
                    <option value="not_reviewed">{{ $t('Not reviewed') }}</option>
                </select>
                <button @click="applySearch" class="cvr-btn-secondary px-3 py-2 rounded border text-sm">{{ $t('Search') }}</button>
            </div>

            <!-- Table -->
            <div v-if="tabLoading" class="text-center py-3 text-sm cvr-text-muted">{{ $t('Loading...') }}</div>
            <div class="cvr-card-bg cvr-border border rounded-lg overflow-hidden overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="cvr-table-head">
                        <tr>
                            <th class="px-3 py-3 text-start">#</th>
                            <th class="px-3 py-3 text-start">{{ $t('Serial') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('Transaction Name') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('Beneficiary') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('Source') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('Status') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('Bank Name') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('LG Code') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('LG Amount') }}</th>
                            <th v-if="activeTab === 'advanced-payment-lgs'" class="px-3 py-3 text-start">{{ $t('LG Current Amount') }}</th>
                            <th v-if="activeTab === 'advanced-payment-lgs'" class="px-3 py-3 text-start">{{ $t('Activation Date') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('Issuance Date') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('Renewal Date') }}</th>
                            <th class="px-3 py-3 text-start">{{ $t('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, index) in currentTab.rows" :key="row.id" class="cvr-table-row">
                            <td class="px-3 py-3 cvr-text-secondary">{{ rowOffset + index + 1 }}</td>
                            <td class="px-3 py-3 whitespace-nowrap cvr-text-secondary">{{ row.serial || '—' }}</td>
                            <td class="px-3 py-3 cvr-text-primary max-w-[12rem] break-words">{{ row.transaction_name }}</td>
                            <td class="px-3 py-3 cvr-text-secondary max-w-[12rem] break-words">{{ row.beneficiary_name }}</td>
                            <td class="px-3 py-3 cvr-text-secondary">{{ row.source_formatted }}</td>
                            <td class="px-3 py-3">
                                <span
                                    class="cvr-badge"
                                    :class="row.is_cancelled || row.is_expired ? 'cvr-badge-overdue' : 'cvr-badge-active'"
                                >{{ row.status_formatted }}</span>
                                <span
                                    v-if="!row.is_activated"
                                    class="cvr-badge cvr-badge-pending ms-1"
                                    :title="$t('Enter the Activation Date from Edit once the bank activates this LG.')"
                                >{{ $t('Unactivated') }}</span>
                            </td>
                            <td class="px-3 py-3 cvr-text-secondary max-w-[10rem] break-words">{{ row.bank_name }}</td>
                            <td class="px-3 py-3 cvr-text-secondary">{{ row.lg_code }}</td>
                            <td class="px-3 py-3 cvr-num">{{ row.lg_amount_formatted }} <span class="cvr-text-muted">{{ row.lg_currency }}</span></td>
                            <td v-if="activeTab === 'advanced-payment-lgs'" class="px-3 py-3 cvr-num-green">{{ row.lg_current_amount_formatted }} <span class="cvr-text-muted">{{ row.lg_currency }}</span></td>
                            <td v-if="activeTab === 'advanced-payment-lgs'" class="px-3 py-3 whitespace-nowrap cvr-text-secondary">{{ row.activation_date_formatted || '—' }}</td>
                            <td class="px-3 py-3 whitespace-nowrap cvr-text-secondary">{{ row.issuance_date_formatted }}</td>
                            <td class="px-3 py-3 whitespace-nowrap cvr-text-secondary">{{ row.renewal_date_formatted }}</td>
                            <td class="px-3 py-3">
                                <!-- 3 per row on every screen. Not grid-cols-3: app.css stacks that to one column on phones. -->
                                <div class="grid grid-cols-[repeat(3,max-content)] items-center gap-1.5">
                                    <RecordLogButton subject="LetterOfGuaranteeIssuance" :id="row.id" :company-id="company.id" />
                                    <ReviewButton
                                        movement="letter-of-guarantee-issuance"
                                        :id="row.id"
                                        :company-id="company.id"
                                        :state="row.review"
                                        :can-review="canReview"
                                    />
                                    <button v-if="row.has_comment" @click="commentTarget = row" class="cvr-action-btn" :title="$t('User Comment')">💬</button>
                                    <button v-if="row.fully_integrated_with_odoo" @click="odooTarget = row" class="cvr-action-btn" :title="$t('Odoo References')">👍</button>
                                    <button v-if="row.has_odoo_error" @click="odooErrorTarget = row" class="cvr-action-btn" style="color: #EF4444;" :title="$t('Odoo Error')">🐛</button>
                                    <Link v-if="!row.review?.is_reviewed && permissions.canRenew && row.is_activated" :href="row.renewal_date_url" class="cvr-action-btn" :title="$t('Renewal')">🔄</Link>

                                    <button v-if="!row.review?.is_reviewed && permissions.canCancel && (row.is_running || row.is_expired)" @click="openCancel(row)" class="cvr-action-btn" :title="$t('Cancel Letter')">🚫</button>
                                    <button v-if="!row.review?.is_reviewed && permissions.canUpdate && row.is_running && row.is_advanced_payment && row.is_activated" @click="openAdvancedPayment(row)" class="cvr-action-btn" :title="$t('Amount To Be Decreased')">⚖️</button>
                                    <button v-if="row.is_cancelled" @click="openCancellationDate(row)" class="cvr-action-btn" :title="$t('Cancellation Date')">📅</button>
                                    <button v-if="!row.review?.is_reviewed && permissions.canCancel && row.is_cancelled" @click="openBackToRunning(row)" class="cvr-action-btn" :title="$t('Back To Running')">↩️</button>

                                    <Link v-if="permissions.canUpdate && !row.is_cancelled" :href="row.edit_url" class="cvr-btn-secondary inline-flex items-center px-2 py-1 rounded border text-xs">{{ $t('Edit') }}</Link>
                                    <button v-if="permissions.canDelete && !row.is_cancelled" @click="confirmDelete(row)" class="cvr-btn-danger inline-flex items-center px-2 py-1 rounded border text-xs">{{ $t('Delete') }}</button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="currentTab.rows.length === 0">
                            <td colspan="14" class="px-4 py-8 text-center cvr-text-muted">
                                {{ $t('No LG Issuance records found.') }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <div v-if="currentTab.last_page > 1" class="flex items-center justify-between mt-4 text-sm">
                <p class="cvr-text-muted">{{ currentTab.total }} {{ $t('total records') }}</p>
                <div class="flex items-center gap-1">
                    <button
                        @click="goToPage(currentTab.current_page - 1)"
                        :disabled="currentTab.current_page === 1"
                        class="cvr-btn-secondary px-3 py-1.5 rounded border text-xs"
                        :class="{ 'opacity-40 cursor-not-allowed': currentTab.current_page === 1 }"
                    >‹</button>
                    <template v-for="(p, i) in pageWindow" :key="i">
                        <span v-if="p === 'gap'" class="px-2 cvr-text-muted">…</span>
                        <button
                            v-else
                            @click="goToPage(p)"
                            class="px-3 py-1.5 rounded border text-xs"
                            :class="p === currentTab.current_page ? 'cvr-btn-primary' : 'cvr-btn-secondary'"
                        >{{ p }}</button>
                    </template>
                    <button
                        @click="goToPage(currentTab.current_page + 1)"
                        :disabled="currentTab.current_page === currentTab.last_page"
                        class="cvr-btn-secondary px-3 py-1.5 rounded border text-xs"
                        :class="{ 'opacity-40 cursor-not-allowed': currentTab.current_page === currentTab.last_page }"
                    >›</button>
                </div>
            </div>

            <!-- Cancel modal -->
            <div v-if="cancelTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-lg">
                    <h2 class="text-lg font-medium cvr-text-primary mb-4">{{ $t('Do you want to cancel this letter?') }}</h2>
                    <div class="cvr-form-grid-2 mb-4">
                        <div>
                            <label class="cvr-form-label">{{ $t('Bank Name') }}</label>
                            <input disabled :value="cancelTarget.bank_name" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('LG Code') }}</label>
                            <input disabled :value="cancelTarget.lg_code" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('LG Current Amount') }}</label>
                            <input disabled :value="`${cancelTarget.lg_current_amount_formatted} ${cancelTarget.lg_currency || ''}`" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('Cancellation Date') }} *</label>
                            <input v-model="cancelForm.cancellation_date" type="date" :min="cancelTarget.movement_date || undefined" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                    </div>
                    <div class="flex justify-end gap-2">
                        <button @click="cancelTarget = null" :disabled="cancelling" class="cvr-btn-secondary px-3 py-1.5 rounded border disabled:opacity-60">{{ $t('Close') }}</button>
                        <button @click="submitCancel" :disabled="cancelling" class="cvr-btn-danger px-3 py-1.5 rounded border disabled:opacity-60">{{ cancelling ? $t('Saving...') : $t('Confirm') }}</button>
                    </div>
                </div>
            </div>

            <!-- Cancellation date modal -->
            <div v-if="cancellationDateTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-sm">
                    <h2 class="text-lg font-medium cvr-text-primary mb-4">{{ $t('Cancellation Date') }}</h2>
                    <label class="cvr-form-label">{{ $t('Cancellation Date') }}</label>
                    <input disabled :value="cancellationDateTarget.cancellation_date_formatted || '—'" class="cvr-input w-full px-3 py-2 rounded mb-4" />
                    <div class="flex justify-end">
                        <button @click="cancellationDateTarget = null" class="cvr-btn-secondary px-3 py-1.5 rounded border">{{ $t('Close') }}</button>
                    </div>
                </div>
            </div>

            <!-- Back To Running modal -->
            <div v-if="backToRunningTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-lg">
                    <h2 class="text-lg font-medium cvr-text-primary mb-4">
                        {{ $t('Do you want to change LG status back to Running?') }}
                    </h2>
                    <div class="cvr-form-grid-2 mb-4">
                        <div>
                            <label class="cvr-form-label">{{ $t('Bank Name') }}</label>
                            <input disabled :value="backToRunningTarget.bank_name" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('LG Amount') }}</label>
                            <input disabled :value="`${backToRunningTarget.lg_amount_formatted} ${backToRunningTarget.lg_currency || ''}`" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                    </div>
                    <div class="flex justify-end gap-2">
                        <button @click="backToRunningTarget = null" :disabled="backingToRunning" class="cvr-btn-secondary px-3 py-1.5 rounded border disabled:opacity-60">{{ $t('Close') }}</button>
                        <button @click="submitBackToRunning" :disabled="backingToRunning" class="cvr-btn-primary px-3 py-1.5 rounded disabled:opacity-60">{{ backingToRunning ? $t('Saving...') : $t('Confirm') }}</button>
                    </div>
                </div>
            </div>

            <!-- Advanced Payment modal -->
            <div v-if="advancedPaymentTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-3xl">
                    <h2 class="text-lg font-medium cvr-text-primary mb-4">
                        {{ $t('Amount To Be Decreased —') }} {{ advancedPaymentTarget.transaction_name }}
                    </h2>
                    <div class="cvr-form-grid-4 mb-4 items-end">
                        <div>
                            <label class="cvr-form-label">{{ $t('Bank Name') }}</label>
                            <input disabled :value="advancedPaymentTarget.bank_name" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('LG Amount') }}</label>
                            <input disabled :value="`${advancedPaymentTarget.lg_amount_formatted} ${advancedPaymentTarget.lg_currency || ''}`" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('Date') }} *</label>
                            <input v-model="newAdvancedPaymentForm.date" type="date" :min="advancedPaymentTarget.movement_date || undefined" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('Amount To Be Decreased') }} *</label>
                            <input v-model="newAdvancedPaymentForm.amount" type="number" step="any" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                    </div>

                    <table class="min-w-full text-sm mb-4">
                        <thead class="cvr-table-head">
                            <tr>
                                <th class="px-3 py-2 text-start">#</th>
                                <th class="px-3 py-2 text-start">{{ $t('Date') }}</th>
                                <th class="px-3 py-2 text-start">{{ $t('Amount') }}</th>
                                <th class="px-3 py-2 text-start">{{ $t('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(h, i) in advancedPaymentTarget.advanced_payment_histories" :key="h.id" class="cvr-table-row">
                                <td class="px-3 py-2 cvr-text-secondary">{{ i + 1 }}</td>
                                <td class="px-3 py-2 whitespace-nowrap cvr-text-secondary">{{ h.date_formatted }}</td>
                                <td class="px-3 py-2 cvr-num">{{ h.amount_formatted }}</td>
                                <td class="px-3 py-2">
                                    <div class="flex items-center gap-2">
                                        <button v-if="permissions.canUpdate" @click="openEditAdvancedPayment(h)" class="cvr-btn-secondary inline-flex items-center px-2 py-1 rounded border text-xs">{{ $t('Edit') }}</button>
                                        <button v-if="permissions.canUpdate" @click="confirmDeleteAdvancedPayment(h)" class="cvr-btn-danger inline-flex items-center px-2 py-1 rounded border text-xs">{{ $t('Delete') }}</button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="advancedPaymentTarget.advanced_payment_histories.length === 0">
                                <td colspan="4" class="px-3 py-6 text-center cvr-text-muted">{{ $t('No advanced payments yet.') }}</td>
                            </tr>
                        </tbody>
                    </table>

                    <div class="flex justify-end gap-2">
                        <button @click="advancedPaymentTarget = null" class="cvr-btn-secondary px-3 py-1.5 rounded border">{{ $t('Close') }}</button>
                        <button @click="submitNewAdvancedPayment" class="cvr-btn-primary px-3 py-1.5 rounded">{{ $t('Confirm') }}</button>
                    </div>
                </div>
            </div>

            <!-- Edit Advanced Payment modal -->
            <div v-if="editAdvancedPaymentTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-md">
                    <h2 class="text-lg font-medium cvr-text-primary mb-4">{{ $t('Edit Amount To Be Decreased') }}</h2>
                    <div class="cvr-form-grid-2 mb-4">
                        <div>
                            <label class="cvr-form-label">{{ $t('Date') }} *</label>
                            <input v-model="editAdvancedPaymentForm.decrease_date" type="date" :min="advancedPaymentTarget?.movement_date || undefined" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                        <div>
                            <label class="cvr-form-label">{{ $t('Amount To Be Decreased') }} *</label>
                            <input v-model="editAdvancedPaymentForm.amount_to_be_decreased" type="number" step="any" class="cvr-input w-full px-3 py-2 rounded" />
                        </div>
                    </div>
                    <div class="flex justify-end gap-2">
                        <button @click="editAdvancedPaymentTarget = null" class="cvr-btn-secondary px-3 py-1.5 rounded border">{{ $t('Close') }}</button>
                        <button @click="submitEditAdvancedPayment" class="cvr-btn-primary px-3 py-1.5 rounded">{{ $t('Confirm') }}</button>
                    </div>
                </div>
            </div>

            <!-- Delete Advanced Payment confirmation -->
            <div v-if="deleteAdvancedPaymentTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-sm">
                    <h2 class="text-lg font-medium cvr-text-primary mb-4">{{ $t('Do you want to delete this item?') }}</h2>
                    <div class="flex justify-end gap-2">
                        <button @click="deleteAdvancedPaymentTarget = null" class="cvr-btn-secondary px-3 py-1.5 rounded border">{{ $t('Close') }}</button>
                        <button @click="destroyAdvancedPayment" :disabled="deletingAdvancedPayment" class="cvr-btn-danger px-3 py-1.5 rounded border">{{ deletingAdvancedPayment ? $t('Deleting...') : $t('Confirm Delete') }}</button>
                    </div>
                </div>
            </div>

            <!-- Delete confirmation -->
            <div v-if="deleteTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-sm">
                    <h2 class="text-lg font-medium cvr-text-primary mb-4">{{ $t('Do you want to delete this item?') }}</h2>
                    <div class="flex justify-end gap-2">
                        <button @click="deleteTarget = null" class="cvr-btn-secondary px-3 py-1.5 rounded border">{{ $t('Close') }}</button>
                        <button @click="destroyRow" :disabled="deletingRow" class="cvr-btn-danger px-3 py-1.5 rounded border">{{ deletingRow ? $t('Deleting...') : $t('Confirm Delete') }}</button>
                    </div>
                </div>
            </div>

            <!-- User Comment -->
            <div v-if="commentTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-md">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-lg font-medium cvr-text-primary">{{ $t('User Comment') }}</h2>
                        <button @click="commentTarget = null" class="cvr-btn-secondary px-3 py-1.5 rounded border">{{ $t('Close') }}</button>
                    </div>
                    <p class="cvr-text-secondary">{{ commentTarget.user_comment }}</p>
                </div>
            </div>

            <!-- Odoo References -->
            <div v-if="odooTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-md">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-lg font-medium cvr-text-primary">{{ $t('Odoo References') }}</h2>
                        <button @click="odooTarget = null" class="cvr-btn-secondary px-3 py-1.5 rounded border">{{ $t('Close') }}</button>
                    </div>
                    <ul class="text-sm cvr-text-secondary list-disc ps-5 space-y-1">
                        <li v-for="(name, i) in odooTarget.odoo_reference_names" :key="i">{{ name }}</li>
                    </ul>
                </div>
            </div>

            <!-- Odoo Error -->
            <div v-if="odooErrorTarget" class="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
                <div class="cvr-modal rounded-lg p-6 w-full max-w-lg">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-lg font-medium cvr-num-red">{{ $t('Odoo Error') }}</h2>
                        <button @click="odooErrorTarget = null" class="cvr-btn-secondary px-3 py-1.5 rounded border">{{ $t('Close') }}</button>
                    </div>
                    <p class="text-sm cvr-text-primary whitespace-pre-wrap">{{ odooErrorTarget.odoo_error }}</p>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
