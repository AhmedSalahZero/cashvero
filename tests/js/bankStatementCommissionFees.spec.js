// @vitest-environment jsdom
// Bank statement — the commission fees pencil (run: npm test)
// Location: resources/js/Pages/Statements/BankStatement/Result.vue
//
// The pencil opens the LG commission Confirm. A letter of credit commission sits in the same
// statement with no LG behind it, and confirming it used to end in a 500. The server now answers
// with a message (BankStatementController::updateCommissionFees), and the page no longer offers it.
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { render() { return this.$slots.default?.() } } }))

const { button, click, lastCall, mount, reset } = await import('./helpers.js')
const Result = (await import('@/Pages/Statements/BankStatement/Result.vue')).default

const row = (overrides) => ({
  id: 1,
  date: '10-01-2026',
  rawDate: '2026-01-10',
  beginningBalance: 0,
  debit: 0,
  credit: 5000,
  endBalance: -5000,
  reviewedText: '',
  comment: 'Commission Fees',
  userComment: null,
  isCommissionFees: false,
  interestType: null,
  letterOfGuaranteeIssuanceId: null,
  ...overrides,
})

const lgCommission = row({ id: 11, isCommissionFees: true, letterOfGuaranteeIssuanceId: 42 })
const lcCommission = row({ id: 12, isCommissionFees: true, letterOfGuaranteeIssuanceId: null, credit: 3700 })
const otherRow = row({ id: 13 })

const props = {
  company: { id: 7 },
  currency: 'EGP',
  isCurrentAccount: true,
  isMediumTermLoan: false,
  statementModelName: 'CurrentAccountBankStatement',
  kpis: { beginningBalance: 0, endingBalance: 0, totalDebit: 0, totalCredit: 0, transactionCount: 3 },
  paginator: { data: [lgCommission, lcCommission, otherRow], links: [], current_page: 1, last_page: 1, total: 3 },
  urls: { backUrl: '/7/back', exportUrl: '/7/export', updateCommissionFeesUrl: '/7/update-commission-fees', updateBankStatementRowUrl: '/7/update-row' },
}

const pencils = (root) => [...root.querySelectorAll('button[title="Edit Commission Fees"]')]

beforeEach(() => reset())

describe('the commission fees pencil', () => {
  it('shows only on the commission row of an LG', async () => {
    const root = await mount(Result, props)

    expect(pencils(root)).toHaveLength(1)
    expect(pencils(root)[0].closest('tr').textContent).toContain('5,000')
    expect(root.textContent).toContain('3,700')
  })

  it('sends the LG row to Confirm', async () => {
    const root = await mount(Result, props)

    await click(pencils(root)[0])
    await click(button(root, 'Confirm'))

    expect(lastCall(props.urls.updateCommissionFeesUrl).data).toEqual({
      statement_model_name: 'CurrentAccountBankStatement',
      statement_id: 11,
      credit: 5000,
      date: '2026-01-10',
    })
  })
})
