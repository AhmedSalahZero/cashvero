// @vitest-environment jsdom
/** The invoice form says which due date will be saved when the field is left empty. */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, reset } from './helpers.js'

vi.mock('@inertiajs/vue3', async () => {
  const { reactive } = await import('vue')
  const mock = (await import('./helpers.js')).inertiaMock()
  return { ...mock, useForm: (initial) => reactive(mock.useForm(initial)) }
})
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k) => k }) }))
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { setup: (_, { slots }) => () => slots.default() } }))

import InvoiceForm from '@/Pages/InvoiceUpload/InvoiceForm.vue'

const HINT = 'Left empty, it will be saved as'

async function form(invoiceDate, dueDate, days, allowDueBeforeInvoiceDate = false) {
  return mount(InvoiceForm, {
    modelName: 'CustomerInvoice', modelDisplayName: 'Customer Invoice', dueDaysField: 'expected_collection_days',
    allowDueBeforeInvoiceDate, projectsUrl: '/p', poOrSoUrl: '/o', submitUrl: '/s', backUrl: '/b', isEdit: false,
    fields: [
      { field: 'invoice_date', label: 'Invoice Date', type: 'date', value: invoiceDate },
      { field: 'expected_collection_days', label: 'Expected Collection Days', type: 'number', value: days },
      { field: 'invoice_due_date', label: 'Invoice Due Date', type: 'date', value: dueDate, min: '2000-01-01', max: '2100-12-31' },
    ],
  })
}

describe('invoice due date hint', () => {
  beforeEach(() => reset())

  it('adds the days to the invoice date', async () => {
    expect((await form('2025-12-31', '', 1)).textContent).toContain(`${HINT} 01-01-2026`)
  })

  it('uses the invoice date itself with no days', async () => {
    expect((await form('2026-06-30', null, 0)).textContent).toContain(`${HINT} 30-06-2026`)
  })

  it('follows what is typed and goes away once a due date is chosen', async () => {
    const root = await form('2026-06-30', '', 0)
    const [, days, due] = root.querySelectorAll('input')
    days.value = '30'
    days.dispatchEvent(new Event('input'))
    await new Promise((r) => setTimeout(r))
    expect(root.textContent).toContain(`${HINT} 30-07-2026`)

    due.value = '2026-08-15'
    due.dispatchEvent(new Event('input'))
    await new Promise((r) => setTimeout(r))
    expect(root.textContent).not.toContain(HINT)
  })

  it.each([['', '', 0], ['2026-06-30', '', 46367], ['2026-06-30', '', -1]])('says nothing for %s / %s / %s', async (date, due, days) => {
    expect((await form(date, due, days)).textContent).not.toContain(HINT)
  })

  it('starts the due date picker at the invoice date', async () => {
    const due = (await form('2026-06-30', '', 0)).querySelectorAll('input')[2]
    expect([due.min, due.max]).toEqual(['2026-06-30', '2100-12-31'])
  })

  it('keeps the plain limit with no invoice date, or where an earlier due date is allowed', async () => {
    expect((await form('', '', 0)).querySelectorAll('input')[2].min).toBe('2000-01-01')
    expect((await form('2026-06-30', '', 0, true)).querySelectorAll('input')[2].min).toBe('2000-01-01')
  })
})
