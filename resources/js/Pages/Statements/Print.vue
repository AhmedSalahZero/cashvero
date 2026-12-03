<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
/**
 * One print sheet for every Statement report.
 *
 * The reports differ in their columns, not in how they should look on
 * paper, so they all render through here: the controller hands over the
 * column headings and the rows, exactly as it hands them to the Excel
 * export. That shared source is the point — the export has always run
 * the query UNPAGINATED, so printing through the same payload prints the
 * whole report rather than the 25 rows that happened to be on screen,
 * and it cannot drift out of step with the workbook.
 */
const props = defineProps({
    company: Object,
    title: String,
    meta: { type: Array, default: () => [] },      // [{ label, value }]
    headings: { type: Array, default: () => [] },
    rows: { type: Array, default: () => [] },      // [{ <heading>: value }]
    numericHeadings: { type: Array, default: () => [] },
    totals: { type: Object, default: null },       // { <heading>: value }
    /* Optional: a report that needs more than one table (a loan's
       installments and its facility ledger, the past and coming halves of
       an aging, a cash flow split into groups of periods) sends them here,
       each with its own headings, rows and totals. Without it the sheet
       prints the single table above, exactly as before. */
    sections: { type: Array, default: () => [] },  // [{ title, headings, rows, numericHeadings, totals }]
    printedAt: String,
});

const tables = computed(() => (props.sections.length
    ? props.sections.map((section) => ({
        title: section.title || '',
        headings: section.headings || [],
        rows: section.rows || [],
        numericHeadings: section.numericHeadings || [],
        totals: section.totals || null,
    }))
    : [{
        title: '',
        headings: props.headings,
        rows: props.rows,
        numericHeadings: props.numericHeadings,
        totals: props.totals,
    }]));

/* The headings are also the keys of each row's cells, so they stay as the
   controller sent them and are translated only where they are shown. A
   heading that is not a dictionary phrase (a period, a bucket) stays as is. */
const { t, te } = useI18n();
const headingLabel = (heading) => (te(heading) ? t(heading) : heading);

const rowCount = computed(() => tables.value.reduce((sum, table) => sum + table.rows.length, 0));

/* A row may say what kind of line it is (`_type`: section, total, net or
   sub) so the paper can set it apart the way the screen does. It is read
   for the class only: cells come from the headings, so it never prints. */
const rowClass = (row) => (row._type ? `row-${row._type}` : '');

/* `window` is not in the template's scope under <script setup>. */
function triggerPrint() {
    window.print();
}

const isNumeric = (table, heading) => table.numericHeadings.includes(heading);

/* Column count decides how tight the table has to be.

   A statement has 8 columns and fits landscape A4 comfortably; an
   uploaded table can carry 18, and at the normal size it simply runs off
   the right edge of the paper — the columns past the margin are printed
   nowhere. Rather than let that happen silently, the sheet steps its own
   type and padding down as the table gets wider. Each table is sized by
   its own columns. */
function density(table) {
    const columns = table.headings.length;
    if (columns > 16) return 'is-xtight';
    if (columns > 11) return 'is-tight';
    return '';
}

/* The payload carries RAW numbers, deliberately: the Excel export shares
   it, and a workbook needs real numbers for its SUM formulas and number
   formats. Paper needs the opposite - "1234.5" is not a figure anyone
   reads - so the money formatting happens here, at render, rather than in
   the payload both sides read. */
function cell(table, row, heading) {
    const value = row[heading];

    if (value === null || value === undefined || value === '') {
        return '';
    }

    if (isNumeric(table, heading) && typeof value === 'number') {
        return value.toLocaleString('en-EG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    return value;
}
</script>

<template>
    <div class="print-page">
        <div class="no-print actions">
            <button type="button" class="btn" @click="triggerPrint">{{ $t('Print') }}</button>
        </div>

        <section class="sheet">
            <header class="header">
                <div>
                    <h1>{{ title }}</h1>
                    <p>{{ company.name }}</p>
                </div>
                <div class="meta-right">
                    <p><strong>{{ $t('Printed At') }}</strong> {{ printedAt }}</p>
                    <p><strong>{{ $t('Results') }}</strong> {{ rowCount }}</p>
                </div>
            </header>

            <section v-if="meta.length" class="criteria">
                <div v-for="(item, i) in meta" :key="i">
                    <span>{{ item.label }}</span><strong>{{ item.value }}</strong>
                </div>
            </section>

            <!-- On screen a wide report scrolls rather than bursting out of
                 the sheet; on paper it cannot scroll, so the table shrinks to
                 fit instead (see .is-tight / .is-xtight). -->
            <section v-for="(table, t) in tables" :key="t" class="table-block">
            <h2 v-if="table.title" class="table-title">{{ table.title }}</h2>
            <div class="table-scroll">
            <table class="table" :class="density(table)">
                <thead>
                    <tr>
                        <th v-for="h in table.headings" :key="h" :class="{ num: isNumeric(table, h) }">{{ headingLabel(h) }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, i) in table.rows" :key="i" :class="rowClass(row)">
                        <td v-for="h in table.headings" :key="h" :class="{ num: isNumeric(table, h) }">{{ cell(table, row, h) }}</td>
                    </tr>
                    <tr v-if="table.rows.length === 0">
                        <td :colspan="table.headings.length" class="empty">{{ $t('No Data Found') }}</td>
                    </tr>
                </tbody>
                <tfoot v-if="table.totals">
                    <tr>
                        <th v-for="h in table.headings" :key="h" :class="{ num: isNumeric(table, h) }">{{ table.totals[h] ?? '' }}</th>
                    </tr>
                </tfoot>
            </table>
            </div>
            </section>

            <!-- A report handed over on paper needs somewhere to sign — the
                 same three lines every other printout in this app carries. -->
            <section class="signatures">
                <div><div class="line"></div>{{ $t('Prepared By') }}</div>
                <div><div class="line"></div>{{ $t('Reviewed By') }}</div>
                <div><div class="line"></div>{{ $t('Approved By') }}</div>
            </section>
        </section>
    </div>
</template>

<style scoped>
.print-page { background: #f5f7fb; min-height: 100vh; padding: 24px; color: #1f2937; }
.actions { max-width: 1200px; margin: 0 auto 12px auto; display: flex; justify-content: flex-end; }
.btn { border: 1px solid #cbd5e1; background: #fff; padding: 8px 14px; border-radius: 8px; cursor: pointer; }
.sheet { max-width: 1200px; margin: 0 auto; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 24px; }
.header { display: flex; justify-content: space-between; gap: 16px; border-bottom: 2px solid #e5e7eb; padding-bottom: 14px; margin-bottom: 14px; }
.header h1 { margin: 0; font-size: 22px; }
.header p { margin: 6px 0 0 0; color: #64748b; }
.meta-right p { margin: 0 0 6px 0; font-size: 13px; }
.criteria { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px 20px; margin-bottom: 16px; }
.criteria span { display: block; font-size: 12px; color: #64748b; }
.criteria strong { font-size: 13px; }
.table-scroll { overflow-x: auto; }
/* fixed layout: the columns share the page evenly instead of each one
   widening to fit its longest cell, which is what pushed a wide report
   past the paper. */
.table { width: 100%; table-layout: fixed; border-collapse: collapse; font-size: 12px; }
.table th, .table td {
    border: 1px solid #e5e7eb; padding: 6px 8px; text-align: start; vertical-align: top;
    overflow-wrap: anywhere; word-break: break-word;
}
.table.is-tight th, .table.is-tight td { padding: 4px 5px; }
.table.is-xtight th, .table.is-xtight td { padding: 3px 4px; }
/* The row number needs a few characters, not an equal share of the page —
   under fixed layout it would otherwise take as much width as a supplier
   name and starve the columns that carry the report. */
.table th:first-child, .table td:first-child {
    width: 5ch; text-align: end; white-space: nowrap; overflow-wrap: normal; word-break: normal;
}
.table thead th { background: #f8fafc; }
.table tfoot th { background: #f8fafc; }
.num { text-align: end !important; direction: ltr; }
/* Figures only refuse to wrap while there is room for them; in a tight
   table a wrapped figure beats a clipped one. */
.table:not(.is-tight):not(.is-xtight) .num { white-space: nowrap; }
.empty { text-align: center; color: #64748b; padding: 24px; }
/* Several tables on one sheet: each one titled, with room between them. */
.table-block + .table-block { margin-top: 20px; }
.table-title { margin: 0 0 8px 0; font-size: 15px; }
/* Row kinds, as the screen sets them apart. */
.table tr.row-section td { background: #f1f5f9; font-weight: 700; }
.table tr.row-total td, .table tr.row-net td { font-weight: 700; }
.table tr.row-net td { border-top: 2px solid #94a3b8; }
.table tr.row-sub td { color: #475569; }
.table tr.row-sub td:nth-child(2) { padding-inline-start: 18px; }
/* Signature lines belong on the paper copy, not on screen. */
.signatures { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 24px; margin-top: 36px; }
.signatures div { text-align: center; font-size: 12px; color: #64748b; }
.signatures .line { border-top: 1px solid #94a3b8; margin-bottom: 6px; padding-top: 0; height: 34px; }

@media print {
    /* Landscape: a statement is a wide table, and portrait shears the
       right-hand columns off the page. */
    @page { size: A4 landscape; margin: 10mm; }

    .no-print { display: none !important; }

    /* min-height: 100vh is right on screen and wrong on paper — it forces
       a full viewport height and prints a trailing blank page. */
    .print-page { background: #fff; padding: 0; min-height: 0; }
    .sheet { border: 0; border-radius: 0; max-width: 100%; padding: 0; }

    /* pt, not px: page geometry is physical. */
    body { font-size: 9pt; }
    .header h1 { font-size: 15pt; }
    .table { font-size: 8pt; }
    /* Wider reports step down so every column stays on the page. */
    .table.is-tight { font-size: 6.5pt; }
    .table.is-xtight { font-size: 5.5pt; }

    /* The scroll wrapper is a screen affordance; on paper it must not
       clip anything. */
    .table-scroll { overflow: visible !important; }

    /* A statement runs to many pages: the column headings have to repeat
       on each one, or page two is a wall of unlabelled numbers, and the
       totals row has to stay whole. */
    thead { display: table-header-group; }
    tfoot { display: table-footer-group; }
    .table tr { page-break-inside: avoid; }
    h1 { page-break-after: avoid; }
    .table-title { font-size: 11pt; page-break-after: avoid; }
    /* A section band loses its background on paper; a rule keeps it apart. */
    .table tr.row-section td { background: transparent; border-top: 2px solid #94a3b8; }
    .criteria { page-break-inside: avoid; page-break-after: avoid; }

    /* Browsers drop backgrounds when printing, so the heading row would
       lose its separation — the heavier rule keeps it. */
    .table thead th { background: transparent; border-bottom: 2px solid #94a3b8; }
    .table tfoot th { background: transparent; border-top: 2px solid #94a3b8; font-weight: 700; }

    .signatures { page-break-inside: avoid; }
}
</style>
