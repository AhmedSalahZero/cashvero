// @vitest-environment jsdom
// Printing a report page that was reached by a POST (run: npm test)
// Location: resources/js/composables/printFormFields.js, resources/js/Pages/CollectionEffectiveness/Result.vue
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { render() { return this.$slots.default?.() } } }))

const { mount, reset } = await import('./helpers.js')
const { printFormFields } = await import('@/composables/printFormFields.js')
const Result = (await import('@/Pages/CollectionEffectiveness/Result.vue')).default

beforeEach(() => reset())

describe('the filters posted again', () => {
  it('sends one input per value, arrays the way Laravel reads them back', () => {
    expect(printFormFields({
      model_type: 'CustomerInvoice',
      start_date: '2026-01-01',
      clients: ['Delta Foods', 'Nile Trading'],
      business_units: [],
      currency: null,
    })).toEqual([
      { name: 'model_type', value: 'CustomerInvoice' },
      { name: 'start_date', value: '2026-01-01' },
      { name: 'clients[0]', value: 'Delta Foods' },
      { name: 'clients[1]', value: 'Nile Trading' },
    ])
  })
})

describe('the Effectiveness Index print button', () => {
  const props = {
    reportName: 'Collection Effectiveness Index',
    tableHeaders: ['2026-01-01/2026-06-30'],
    customerOrSupplierNameText: 'Customer Name',
    rows: [{ name: 'Delta Foods', values: { '2026-01-01/2026-06-30': 25 }, total: 25 }],
    allCompanyRow: { values: { '2026-01-01/2026-06-30': 25 }, total: 25 },
    isMonthlyReport: false,
    backUrl: '/7/effectiveness-index-report/collection',
    printUrl: '/7/effectiveness-index-report/collection/print',
    printParams: { model_type: 'CustomerInvoice', clients: ['Delta Foods'], currency: 'EGP' },
  }

  it('posts the same filters to the print sheet in a new tab', async () => {
    const root = await mount(Result, props)
    const form = root.querySelector('form')

    expect(form.getAttribute('action')).toBe('/7/effectiveness-index-report/collection/print')
    expect(form.getAttribute('method')).toBe('POST')
    expect(form.getAttribute('target')).toBe('_blank')
    expect(Object.fromEntries([...form.querySelectorAll('input')].map((i) => [i.name, i.value]))).toEqual({
      _token: '',
      model_type: 'CustomerInvoice',
      'clients[0]': 'Delta Foods',
      currency: 'EGP',
    })
  })

  it('offers nothing to print when no row came back', async () => {
    const root = await mount(Result, { ...props, rows: [] })
    expect(root.querySelector('form')).toBeNull()
  })
})
