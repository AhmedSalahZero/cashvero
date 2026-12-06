// @vitest-environment jsdom
// Bank statement — the end-of-month interest pencil (run: npm test)
// Location: resources/js/Pages/Statements/BankStatement/Result.vue
//
// A figure typed here is the interest the bank really charged. It has to stay as typed, so the
// page always sends is_end_of_month_final; without it the statement trigger works the figure
// out again on the next save (client report, 2026-12-06). An overdraft row's date stays inside its
// month; a current account's may move.
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { render() { return this.$slots.default?.() } } }))

const { button, click, lastCall, mount, reset } = await import('./helpers.js')
const Result = (await import('@/Pages/Statements/BankStatement/Result.vue')).default

const row = (overrides) => ({
  id: 1,
  date: '30-11-2026',
  rawDate: '2026-11-30',
  beginningBalance: -13991859,
  debit: 0,
  credit: 200355.7,
  endBalance: -14192214.7,
  reviewedText: '',
  comment: 'End Of Month Interest',
  userComment: null,
  isCommissionFees: false,
  interestType: 'end_of_month',
  letterOfGuaranteeIssuanceId: null,
  ...overrides,
})

const props = (rows, overrides = {}) => ({
  company: { id: 148 },
  currency: 'EGP',
  isCurrentAccount: false,
  isMediumTermLoan: false,
  statementModelName: 'CleanOverdraftBankStatement',
  kpis: { beginningBalance: 0, endingBalance: 0, totalDebit: 0, totalCredit: 0, transactionCount: rows.length },
  paginator: { data: rows, links: [], current_page: 1, last_page: 1, total: rows.length },
  urls: { backUrl: '/148/back', exportUrl: '/148/export', updateCommissionFeesUrl: '/148/fees', updateBankStatementRowUrl: '/148/update-row' },
  ...overrides,
})

const pencil = (root) => root.querySelector('button[title="Edit End-of-Month Interest"]')
const dateInput = (root) => root.querySelector('input[type="date"]')

beforeEach(() => reset())

describe('the end-of-month interest pencil', () => {
  it('sends the typed figure as final', async () => {
    const root = await mount(Result, props([row({ id: 524 })]))

    await click(pencil(root))
    await click(button(root, 'Confirm'))

    expect(lastCall('/148/update-row').data).toEqual({
      statement_model_name: 'CleanOverdraftBankStatement',
      statement_id: 524,
      credit: 200355.7,
      debit: 0,
      date: '2026-11-30',
      is_end_of_month_final: 1,
    })
  })

  it('keeps an overdraft row on the credit side when it still shows 0', async () => {
    const root = await mount(Result, props([row({ id: 525, credit: 0, rawDate: '2026-12-31', date: '31-12-2026' })]))

    await click(pencil(root))

    expect(root.textContent).toContain('Amount (Credit)')
    await click(button(root, 'Confirm'))
    const data = lastCall('/148/update-row').data
    expect(data.debit).toBe(0)
    expect(data.is_end_of_month_final).toBe(1)
  })

  it('keeps the current account on the debit side, where its interest is', async () => {
    const root = await mount(Result, props(
      [row({ id: 77, credit: 0, debit: 1250 })],
      { isCurrentAccount: true, statementModelName: 'CurrentAccountBankStatement' },
    ))

    await click(pencil(root))

    expect(root.textContent).toContain('Amount (Debit)')
    await click(button(root, 'Confirm'))
    expect(lastCall('/148/update-row').data).toMatchObject({ debit: 1250, credit: 0, is_end_of_month_final: 1 })
  })

  it('limits the date to the row\'s own month', async () => {
    const root = await mount(Result, props([row({ id: 524 })]))

    await click(pencil(root))

    expect(dateInput(root).getAttribute('min')).toBe('2026-11-01')
    expect(dateInput(root).getAttribute('max')).toBe('2026-11-30')
  })

  // A current account's row may move to the next month: company 92 books October's interest on
  // 1 November, the date the bank posts it (user decision 2026-12-06).
  it('leaves the date open on a current account', async () => {
    const root = await mount(Result, props([row({ id: 17795, debit: 164781.28, credit: 0 })], { isCurrentAccount: true, statementModelName: 'CurrentAccountBankStatement' }))

    await click(pencil(root))

    expect(dateInput(root).hasAttribute('min')).toBe(false)
    expect(dateInput(root).hasAttribute('max')).toBe(false)
  })
})
