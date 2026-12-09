// @vitest-environment jsdom
// LG Issuance list — Cancel and Back To Running send one request per click (run: npm test)
// Location: resources/js/Pages/LetterOfGuaranteeIssuance/Index.vue
//
// 3S pressed Confirm twice and the cash cover was refunded twice (2026-11-27).
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { props: ['navUrls'], render() { return this.$slots.default?.() } } }))

const { button, click, ctx, mount, reset } = await import('./helpers.js')
const Index = (await import('@/Pages/LetterOfGuaranteeIssuance/Index.vue')).default

const FINAL = 'final-lgs'
const baseRow = {
  id: 837, serial: 'LG-1', transaction_name: 'Gates', beneficiary_name: 'Bank Club', source_formatted: 'LG Facility',
  bank_name: 'NBE', lg_code: '109164', lg_amount_formatted: '151,247.80', lg_current_amount_formatted: '151,247.80',
  lg_currency: 'EGP', issuance_date_formatted: '13-11-2025', renewal_date_formatted: '13-11-2026', renewal_date: '2026-11-13',
  is_activated: true, is_advanced_payment: false, review: { is_reviewed: false },
  cancel_url: '/148/lg/837/cancel', back_to_running_url: '/148/lg/837/back-to-running', edit_url: '/148/lg/837/edit',
}

const props = (row) => ({
  company: { id: 148 }, canReview: false, activeLgType: FINAL, filterDates: {}, lgTypes: { [FINAL]: 'Final LGs' }, createUrls: {},
  permissions: { canCreate: false, canUpdate: true, canDelete: true, canCancel: true, canRenew: true },
  tabDataUrl: '/148/tab-data', tabs: { [FINAL]: { loaded: true, rows: [row], current_page: 1, last_page: 1, total: 1 } }, navUrls: {},
})

const calls = (url) => ctx.calls.filter((c) => c.url === url)

beforeEach(() => reset())

describe('Cancel', () => {
  it('sends one cancel when Confirm is pressed again, and keeps Close off meanwhile', async () => {
    const root = await mount(Index, props({ ...baseRow, is_running: false, is_expired: true, is_cancelled: false }))
    await click(root.querySelector('button[title="Cancel Letter"]'))

    const confirm = button(root, 'Confirm')
    await click(confirm)
    await click(confirm)

    expect(calls(baseRow.cancel_url)).toHaveLength(1)
    expect(confirm.disabled).toBe(true)
    expect(confirm.textContent).toContain('Saving...')
    expect(button(root, 'Close').disabled).toBe(true)

    // The answer came back: the modal closes and Cancel works again.
    calls(baseRow.cancel_url)[0].options.onFinish()
    await click(root.querySelector('button[title="Cancel Letter"]'))
    expect(button(root, 'Confirm').disabled).toBe(false)
    root.unmount()
  })
})

describe('Back To Running', () => {
  it('sends one request when Confirm is pressed again', async () => {
    const root = await mount(Index, props({ ...baseRow, is_running: false, is_expired: false, is_cancelled: true }))
    await click(root.querySelector('button[title="Back To Running"]'))

    const confirm = button(root, 'Confirm')
    await click(confirm)
    await click(confirm)

    expect(calls(baseRow.back_to_running_url)).toHaveLength(1)
    expect(confirm.disabled).toBe(true)
    root.unmount()
  })
})
