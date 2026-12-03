// @vitest-environment jsdom
// Customers / Suppliers Balances: each currency card names its three figures (run: npm test)
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, reset } from './helpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k) => k }) }))
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { setup: (_, { slots }) => () => slots.default() } }))

import Index from '@/Pages/Balances/Index.vue'

const row = (id, invoices, down, currency = 'EGP') => ({
  client_id: id, client_name: `Client ${id}`, currency, invoices, down_payments: down,
  net_balance: invoices - down, internal_settlements: 0, settlements: [],
})

const many = Array.from({ length: 60 }, (_, i) => row(i + 1, 100, 10))

const cards = [
  { currency: 'EGP', total: 60 * 90, rows: many, all_invoices_url: '/a', coming_dues_url: '/c', past_due_url: '/p', bulk_statement_url: '/b' },
  { currency: 'USD', total: -1142810.78, rows: [row(1, 18071597.42, 19214408.2, 'USD')], all_invoices_url: '/a', coming_dues_url: '/c', past_due_url: '/p', bulk_statement_url: '/b' },
  { currency: 'EURO', total: 0, rows: [], all_invoices_url: '/a', coming_dues_url: '/c', past_due_url: '/p', bulk_statement_url: '/b' },
  { currency: 'main_currency', total: 70, rows: [row(1, 100, 30, 'main_currency')], all_invoices_url: null, coming_dues_url: null, past_due_url: null, bulk_statement_url: '/b' },
]

const page = (modelType) => mount(Index, {
  modelType, title: 'T', company: { id: 1 }, customersOrSupplierText: 'Customers', customersOrSupplierStatementText: 'S',
  mainFunctionalCurrency: 'EGP', currencyCards: cards,
})

/** [[label, value], ...] of one card. */
const figures = (root, index) => [...root.querySelectorAll('.cvr-kpi-card')[index].querySelectorAll('dl > div')]
  .map((line) => [line.querySelector('dt').textContent.trim(), line.querySelector('dd').textContent.trim()])

describe.each(['CustomerInvoice', 'SupplierInvoice'])('%s balance cards', (modelType) => {
  beforeEach(() => reset())

  it('names invoices, down payments and net balance', async () => {
    expect(figures(await page(modelType), 1)).toEqual([
      ['Invoices', '18,071,597.42'], ['Down Payments', '19,214,408.20'], ['Net Balance', '-1,142,810.78'],
    ])
  })

  it('adds up every row, not only the first page, and ignores the search box', async () => {
    const root = await page(modelType)
    const expected = [['Invoices', '6,000.00'], ['Down Payments', '600.00'], ['Net Balance', '5,400.00']]
    expect(figures(root, 0)).toEqual(expected)

    const search = root.querySelector('input[type=text]')
    search.value = 'Client 7'
    search.dispatchEvent(new Event('input'))
    await new Promise((r) => setTimeout(r))
    expect(figures(root, 0)).toEqual(expected)
  })

  it('shows zeros for a currency with no rows, and the main currency card too', async () => {
    const root = await page(modelType)
    expect(figures(root, 2).map(([, v]) => v)).toEqual(['0.00', '0.00', '0.00'])
    expect(figures(root, 3).map(([, v]) => v)).toEqual(['100.00', '30.00', '70.00'])
  })
})

describe('the print button', () => {
  beforeEach(() => reset())

  const printLink = (root) => [...root.querySelectorAll('a')].find((a) => a.textContent.includes('Print'))
  const withPrint = () => mount(Index, {
    modelType: 'CustomerInvoice', title: 'T', company: { id: 1 }, customersOrSupplierText: 'Customers', customersOrSupplierStatementText: 'S',
    mainFunctionalCurrency: 'EGP', currencyCards: cards, printUrl: '/1/customer-balances/CustomerInvoice/print',
  })

  it('prints the open tab and what the search box holds, in a new tab', async () => {
    const root = await withPrint()
    expect(printLink(root).getAttribute('href')).toBe('/1/customer-balances/CustomerInvoice/print?currency=EGP')
    expect(printLink(root).getAttribute('target')).toBe('_blank')

    const search = root.querySelector('input[type=text]')
    search.value = 'Client 7'
    search.dispatchEvent(new Event('input'))
    await new Promise((r) => setTimeout(r))
    expect(printLink(root).getAttribute('href')).toBe('/1/customer-balances/CustomerInvoice/print?currency=EGP&search=Client+7')

    // A search that matches nothing on screen has nothing to print either
    search.value = ' Client 7 '
    search.dispatchEvent(new Event('input'))
    await new Promise((r) => setTimeout(r))
    expect(printLink(root)).toBeUndefined()
  })

  it('follows the tab that is open', async () => {
    const root = await withPrint()
    ;[...root.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Main Currency (EGP)').click()
    await new Promise((r) => setTimeout(r))
    expect(printLink(root).getAttribute('href')).toBe('/1/customer-balances/CustomerInvoice/print?currency=main_currency')
  })

  it('is not offered on a tab with nothing to print', async () => {
    const root = await withPrint()
    ;[...root.querySelectorAll('button')].find((b) => b.textContent.trim() === 'EURO').click()
    await new Promise((r) => setTimeout(r))
    expect(printLink(root)).toBeUndefined()
  })
})
