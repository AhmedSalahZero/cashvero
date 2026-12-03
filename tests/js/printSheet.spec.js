// @vitest-environment jsdom
// The shared print sheet (run: npm test)
// Location: resources/js/Pages/Statements/Print.vue
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
// The sheet's own translations (t/te) read this map; empty means English.
const dictionary = vi.hoisted(() => ({}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k) => dictionary[k] ?? k, te: (k) => k in dictionary }) }))

const { mount, reset } = await import('./helpers.js')
const Print = (await import('@/Pages/Statements/Print.vue')).default

const base = {
  company: { id: 7, name: 'Acme' },
  title: 'Report',
  printedAt: '2026-12-03 10:00',
}

const headingsOf = (table) => [...table.querySelectorAll('thead th')].map((th) => th.textContent.trim())
const cellsOf = (row) => [...row.querySelectorAll('td')].map((td) => td.textContent.trim())

beforeEach(() => {
  reset()
  for (const key of Object.keys(dictionary)) delete dictionary[key]
})

describe('one table, as every report printed until now', () => {
  it('prints the headings, the rows and the totals as before', async () => {
    const root = await mount(Print, {
      ...base,
      headings: ['#', 'Name', 'Amount'],
      rows: [{ '#': 1, Name: 'A', Amount: 1234.5 }],
      numericHeadings: ['Amount'],
      totals: { '#': '', Name: 'Total', Amount: '1,234.50' },
    })

    const tables = root.querySelectorAll('table')
    expect(tables).toHaveLength(1)
    expect(headingsOf(tables[0])).toEqual(['#', 'Name', 'Amount'])
    expect(cellsOf(tables[0].querySelector('tbody tr'))).toEqual(['1', 'A', '1,234.50'])
    expect(tables[0].querySelector('tfoot').textContent).toContain('1,234.50')
    expect(root.textContent).toContain('Results 1')
  })
})

describe('several tables on one sheet', () => {
  const sections = [
    {
      title: 'Past Due',
      headings: ['#', 'Client', 'Total'],
      rows: [
        { '#': 1, Client: 'Client A', Total: 300, _type: 'total' },
        { '#': '', Client: '— INV-1', Total: 300, _type: 'sub' },
      ],
      numericHeadings: ['Total'],
      totals: { '#': '', Client: 'Total', Total: '300.00' },
    },
    {
      title: 'Coming Due',
      headings: ['#', 'Client', ...Array.from({ length: 13 }, (_, i) => `P${i + 1}`)],
      rows: [],
      numericHeadings: [],
    },
  ]

  it('prints each section as its own titled table and no table of its own', async () => {
    const root = await mount(Print, { ...base, sections })

    const tables = root.querySelectorAll('table')
    expect(tables).toHaveLength(2)
    expect(root.textContent).toContain('Past Due')
    expect(root.textContent).toContain('Coming Due')
    expect(headingsOf(tables[0])).toEqual(['#', 'Client', 'Total'])
    expect(tables[0].querySelector('tfoot').textContent).toContain('300.00')
  })

  it('never prints the row type as a cell, and marks the row with it', async () => {
    const root = await mount(Print, { ...base, sections })

    const [clientRow, invoiceRow] = root.querySelectorAll('table')[0].querySelectorAll('tbody tr')
    expect(cellsOf(clientRow)).toEqual(['1', 'Client A', '300.00'])
    expect(clientRow.classList.contains('row-total')).toBe(true)
    expect(invoiceRow.classList.contains('row-sub')).toBe(true)
    expect(root.textContent).not.toContain('_type')
  })

  it('sizes each table by its own columns', async () => {
    const root = await mount(Print, { ...base, sections })

    const [narrow, wide] = root.querySelectorAll('table')
    expect(narrow.classList.contains('is-tight')).toBe(false)
    expect(wide.classList.contains('is-tight')).toBe(true)
  })

  it('counts the rows of every section and says when one section is empty', async () => {
    const root = await mount(Print, { ...base, sections })

    expect(root.textContent).toContain('Results 2')
    expect(root.querySelectorAll('table')[1].textContent).toContain('No Data Found')
    expect(root.querySelectorAll('table')[0].textContent).not.toContain('No Data Found')
  })
})

describe('an Arabic sheet', () => {
  it('shows the column headings in Arabic and still finds every cell under them', async () => {
    Object.assign(dictionary, { Debit: 'مدين', 'Net Balance': 'صافي الرصيد' })
    const root = await mount(Print, {
      ...base,
      headings: ['#', 'Debit', 'Net Balance', 'Week 1 (05-01-2026 – 11-01-2026)'],
      rows: [{ '#': 1, Debit: 10, 'Net Balance': 20, 'Week 1 (05-01-2026 – 11-01-2026)': 30 }],
      numericHeadings: ['Debit', 'Net Balance'],
      totals: { '#': '', Debit: '10.00', 'Net Balance': '20.00', 'Week 1 (05-01-2026 – 11-01-2026)': '' },
    })

    const table = root.querySelector('table')
    expect(headingsOf(table)).toEqual(['#', 'مدين', 'صافي الرصيد', 'Week 1 (05-01-2026 – 11-01-2026)'])
    expect(cellsOf(table.querySelector('tbody tr'))).toEqual(['1', '10.00', '20.00', '30'])
    expect(table.querySelector('tfoot').textContent).toContain('20.00')
  })
})
