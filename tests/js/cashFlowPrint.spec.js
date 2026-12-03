// @vitest-environment jsdom
// Printing the Cash Flow report (run: npm test)
// Location: resources/js/Pages/CashFlowReport/Result.vue
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { render() { return this.$slots.default?.() } } }))
// The page's own translations (t/te) read this map; empty means English.
const dictionary = vi.hoisted(() => ({}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k) => dictionary[k] ?? k, te: (k) => k in dictionary }) }))

const { mount, reset } = await import('./helpers.js')
const Result = (await import('@/Pages/CashFlowReport/Result.vue')).default

// jsdom has no form submission; the tests read the payload the form would send.
HTMLFormElement.prototype.submit = () => {}

beforeEach(() => {
  reset()
  for (const key of Object.keys(dictionary)) delete dictionary[key]
})

// Two weeks of 2026, then the first week of 2027: "Week 1" shows up twice.
const props = {
  company: { id: 7, name: 'Delta' },
  weeks: { '1-2026': 1, '2-2026': 2, '1-2027': 1 },
  dates: {
    '1-2026': { start_date: '2026-01-05', end_date: '2026-01-11' },
    '2-2026': { start_date: '2026-01-12', end_date: '2026-01-18' },
    '1-2027': { start_date: '2027-01-04', end_date: '2027-01-10' },
  },
  allCurrencies: ['EGP'],
  finalResult: {
    EGP: {
      customers: {
        'Checks Collected': {
          total: { '1-2026': 100, '2-2026': 50, '1-2027': 0 },
          'Delta Foods': { label: 'Delta Foods (Cairo)', weeks: { '1-2026': 100, '2-2026': 50, '1-2027': 0 } },
        },
      },
    },
  },
  reportInterval: 'weekly',
  title: 'Cash Flow Report',
  cashProjections: { in: [], out: [] },
  urls: {
    index: '/7/cashflow-report',
    exportExcel: '/7/cashflow-report-export',
    print: '/7/cashflow-report-print',
  },
}

const printForm = (root) => root.querySelector('form[action="/7/cashflow-report-print"]')

describe('the Cash Flow print button', () => {
  it('posts the table on screen to the print sheet in a new tab', async () => {
    const root = await mount(Result, props)
    const form = printForm(root)

    expect(form).not.toBeNull()
    expect(form.getAttribute('method')).toBe('POST')
    expect(form.getAttribute('target')).toBe('_blank')

    root.querySelector('[data-test="print"]').click()
    await new Promise((r) => setTimeout(r))
    const payload = JSON.parse(form.querySelector('input[name="payload"]').value)

    expect(payload.currency).toBe('EGP')
    expect(payload.rows[0]).toEqual({ label: 'Checks Collected', type: 'row', values: [100, 50, 0], total: 150 })
    // The sheet names a customer the way the screen does, not by its key.
    expect(payload.rows[1]).toEqual({ label: '— Delta Foods (Cairo)', type: 'sub', values: [100, 50, 0], total: 150 })
  })

  it('tells weeks of different years apart', async () => {
    const root = await mount(Result, props)
    root.querySelector('[data-test="print"]').click()
    await new Promise((r) => setTimeout(r))
    const payload = JSON.parse(printForm(root).querySelector('input[name="payload"]').value)

    expect(payload.periodLabels).toEqual([
      'Week 1 (05-01-2026 – 11-01-2026)',
      'Week 2 (12-01-2026 – 18-01-2026)',
      'Week 1 (04-01-2027 – 10-01-2027)',
    ])
  })

  it('leaves the Excel export as it was', async () => {
    const root = await mount(Result, props)
    root.querySelector('[data-test="export"]').click()
    await new Promise((r) => setTimeout(r))
    const payload = JSON.parse(root.querySelector('form[action="/7/cashflow-report-export"] input[name="payload"]').value)

    expect(payload.periodLabels).toEqual(['Week 1', 'Week 2', 'Week 1'])
    expect(payload.rows[1]).toEqual({ label: '— Delta Foods', type: 'row', values: [100, 50, 0], total: 150 })
  })

  it('shows, exports and prints the row names in Arabic when the screen is Arabic', async () => {
    // The server sends the row names in English; the page translates them where it shows them.
    Object.assign(dictionary, { 'Checks Collected': 'الشيكات المحصلة' })
    const root = await mount(Result, props)

    expect(root.querySelector('tbody td').textContent).toContain('الشيكات المحصلة')

    root.querySelector('[data-test="print"]').click()
    await new Promise((r) => setTimeout(r))
    expect(JSON.parse(printForm(root).querySelector('input[name="payload"]').value).rows[0].label).toBe('الشيكات المحصلة')

    root.querySelector('[data-test="export"]').click()
    await new Promise((r) => setTimeout(r))
    const exported = JSON.parse(root.querySelector('form[action="/7/cashflow-report-export"] input[name="payload"]').value)
    expect(exported.rows[0].label).toBe('الشيكات المحصلة')
    // A customer name that is not a phrase of the dictionary stays as it is.
    expect(exported.rows[1].label).toBe('— Delta Foods')
  })
})

