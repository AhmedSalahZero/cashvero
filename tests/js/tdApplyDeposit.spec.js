// @vitest-environment jsdom
// Time Of Deposits > Running > Apply TD Deposit Maturity (run: npm test)
// Location: resources/js/Pages/TimeOfDeposits/Index.vue
//
// A renewal already writes the interest of the new term to the bank statement. The maturity popup
// suggests only the interest that is not recorded yet (maturity_interest_amount from the server),
// so accepting the suggestion does not record the same interest a second time.
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { props: ['navUrls'], render() { return this.$slots.default?.() } } }))
vi.mock('@/Components/RecordLogButton.vue', () => ({ default: { render: () => null } }))
vi.mock('@/Components/Dropdown.vue', () => ({ default: { render() { return this.$slots.default?.() } } }))

const { button, click, lastCall, mount, reset } = await import('./helpers.js')
const Index = (await import('@/Pages/TimeOfDeposits/Index.vue')).default

const row = (extra) => ({
  id: 3,
  status: 'running',
  account_number: 'TD-1',
  amount: 100000,
  amount_formatted: '100,000',
  currency: 'EGP',
  is_due_today_or_greater: false,
  settlement_account_id: 9,
  settlement_account_options: [{ id: 9, account_number: 'CA-9' }],
  apply_deposit_url: '/apply/3',
  ...extra,
})

const props = (deposit) => ({
  company: { id: 7 },
  financialInstitution: { id: 5, name: 'Bank Misr' },
  activeTab: 'running',
  filterDates: {},
  canCreate: false,
  deposits: { running: [deposit], matured: [], broken: [] },
  tabUrls: {},
  navUrls: {},
})

async function confirmMaturity(deposit) {
  const root = await mount(Index, props(deposit))
  await click(root.querySelector('button[title="Apply TD Deposit Maturity"]'))
  return root
}

beforeEach(() => reset())

describe('the maturity popup', () => {
  it('suggests no interest when the renewal already recorded it', async () => {
    const root = await confirmMaturity(row({ interest_amount: 2520.55, maturity_interest_amount: 0 }))
    await click(button(root, 'Confirm'))

    expect(lastCall('/apply/3').data.actual_interest_amount).toBe(0)
  })

  it('still suggests the interest of a deposit that was never renewed', async () => {
    const root = await confirmMaturity(row({ interest_amount: 1000, maturity_interest_amount: 1000 }))
    await click(button(root, 'Confirm'))

    expect(lastCall('/apply/3').data.actual_interest_amount).toBe(1000)
  })
})
