// @vitest-environment jsdom
// Time Of Deposit > Renewal Date History: add / edit / delete a renewal (run: npm test)
// Location: resources/js/Pages/TimeOfDeposits/RenewalHistory.vue
//
// The page reads `mode` once when it is set up. After a save the server sends the user back to
// the same page in create mode; if Inertia kept the old page state the form would stay on
// "Edit Renewal" with no update url. The state is kept only when the save was refused, so the
// typed values stay on screen.
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { props: ['navUrls'], render() { return this.$slots.default?.() } } }))
vi.mock('@/Components/FormErrorSummary.vue', () => ({ default: { render: () => null } }))

const { button, click, lastCall, mount, reset } = await import('./helpers.js')
const RenewalHistory = (await import('@/Pages/TimeOfDeposits/RenewalHistory.vue')).default

const props = (mode) => ({
  company: { id: 7 },
  timeOfDeposit: { id: 3, financial_institution_name: 'Bank Misr', account_number: 'TD-1', currency: 'egp', interest_rate_formatted: '10 %', is_expired: true },
  rows: [{ id: 11, renewal_date_formatted: '01-06-2026', is_original: false, days_count: 92, is_last: true, edit_url: '/edit/11', delete_url: '/delete/11' }],
  mode,
  canShowForm: true,
  formDefaults: { expiry_date: '2026-03-01', renewal_date: '2026-06-01', interest_rate: 10, interest_amount: '2,520.55' },
  storeUrl: '/store',
  updateUrl: mode === 'edit' ? '/update/11' : null,
  indexUrl: '/index',
  backUrl: '/back',
  navUrls: {},
})

const saved = { props: { flash: { success: 'Saved' }, errors: {} } }
const refused = { props: { flash: { error: 'This deposit was already renewed from 2026-03-01.' }, errors: {} } }
const invalid = { props: { flash: {}, errors: { renewal_date: 'Renewal Date Must Be Greater Than Expiry Date' } } }

// router.delete(url, options) takes no data, so the stand-in records its options as `data`.
function expectStateKeptOnlyWhenRefused(call) {
  const { preserveState } = call.method === 'delete' ? call.data : call.options
  expect(typeof preserveState).toBe('function')
  expect(preserveState(saved)).toBe(false)
  expect(preserveState(refused)).toBe(true)
  expect(preserveState(invalid)).toBe(true)
}

beforeEach(() => reset({ auth: { permissions: ['time_of_deposit.renew'] } }))

describe('saving a renewal', () => {
  it('leaves edit mode after the edit is saved', async () => {
    const root = await mount(RenewalHistory, props('edit'))
    root.querySelector('form').dispatchEvent(new Event('submit'))

    const call = lastCall('/update/11')
    expect(call.method).toBe('patch')
    expectStateKeptOnlyWhenRefused(call)
  })

  it('clears the form after a new renewal is saved', async () => {
    const root = await mount(RenewalHistory, props('create'))
    root.querySelector('form').dispatchEvent(new Event('submit'))

    expectStateKeptOnlyWhenRefused(lastCall('/store'))
  })

  it('leaves edit mode after a renewal is deleted', async () => {
    const root = await mount(RenewalHistory, props('edit'))
    await click(button(root, 'Delete'))
    await click(button(root, 'Confirm Delete'))

    expectStateKeptOnlyWhenRefused(lastCall('/delete/11'))
  })
})
