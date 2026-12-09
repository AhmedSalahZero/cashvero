// @vitest-environment jsdom
// Bank dropdowns list the banks A to Z (run: npm test)
//
// Most screens already sort the bank list by name. These screens showed the banks in the
// order they were added, so a company that added QNB first saw QNB above Arab Bank.
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { render() { return this.$slots.default?.() } } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k) => k }) }))
vi.mock('@/Components/Charts/DonutChart3D.vue', () => ({ default: { render: () => null } }))
vi.mock('@/Components/Charts/MultiLineChart.vue', () => ({ default: { render: () => null } }))
vi.mock('@/Components/DashboardTabs.vue', () => ({ default: { render: () => null } }))
// The real dropdown only draws its options once opened; a plain select shows the same list.
vi.mock('@/Components/MultiSelectDropdown.vue', () => ({
  default: {
    props: ['options', 'modelValue', 'placeholder'],
    setup: (props) => () => h('select', props.options.map((o) => h('option', { value: o.value }, o.label))),
  },
}))

const { button, click, mount, reset, tick } = await import('./helpers.js')

// Added in this order on purpose: QNB first, so the id order is not the name order.
const NAMES = ['QNB Alahli', 'Arab Bank PLC', 'Banque Misr']
const SORTED = ['Arab Bank PLC', 'Banque Misr', 'QNB Alahli']
const companyBanks = NAMES.map((name, i) => ({ id: i + 1, name }))

/** The bank names of every select that lists the test banks, in screen order. */
function bankSelects(root) {
  return [...root.querySelectorAll('select')]
    .map((select) => [...select.options].map((o) => o.textContent.trim()).filter((t) => NAMES.includes(t)))
    .filter((names) => names.length > 0)
}

function expectSorted(root) {
  const selects = bankSelects(root)
  expect(selects.length).toBeGreaterThan(0)
  for (const names of selects) expect(names).toEqual(SORTED)
}

beforeEach(() => {
  reset()
  window.axios = { get: vi.fn(async () => ({ data: {} })), post: vi.fn(async () => ({ data: {} })) }
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 200, text: async () => '{}', json: async () => ({}) })))
})

const moneyReceivedProps = {
  company: { id: 7 },
  model: { type: 'cheque' },
  customers: [],
  partnerTypes: [],
  moneyTypes: [],
  currencies: [],
  receivingCurrencies: [],
  selectedBranches: [],
  selectedBanks: companyBanks,
  financialInstitutionBanks: [],
  accountTypes: [],
  urls: { store: '/s', update: '/u' },
}

describe('Bank dropdowns are sorted by name', () => {
  it('Money received: drawee bank of the cheque', async () => {
    const Page = (await import('@/Pages/MoneyReceived/Form.vue')).default
    expectSorted(await mount(Page, moneyReceivedProps))
  })

  it('Money received down payment: drawee bank of the cheque', async () => {
    const Page = (await import('@/Pages/MoneyReceived/DownPaymentForm.vue')).default
    expectSorted(await mount(Page, moneyReceivedProps))
  })

  it('Financial institutions: bank to add to the company', async () => {
    const Page = (await import('@/Pages/FinancialInstitutions/Form.vue')).default
    // The server sends { id: name }, the shape Bank::pluck gives.
    const banks = Object.fromEntries(companyBanks.map((b) => [b.id, b.name]))
    expectSorted(await mount(Page, { company: { id: 7 }, model: null, banks, currencies: {}, navUrls: {} }))
  })

  it('Factoring with recourse: bank in the reject dialog', async () => {
    const Page = (await import('@/Pages/FactoringWithRecourse/Index.vue')).default
    const row = { id: 1, is_pending: true, mark_rejected_url: '/r' }
    const root = await mount(Page, {
      company: { id: 7 },
      transactions: { data: [row], links: [] },
      searchFields: {},
      financialInstitutionBanks: companyBanks,
      accountTypes: [],
      canCreate: true,
      filters: {},
      urls: {},
    })
    await click(root.querySelector('button[title="Reject"]'))
    expectSorted(root)
  })

  it('Multiple cash expense: payment bank', async () => {
    const Page = (await import('@/Pages/MultipleCashExpense/Form.vue')).default
    expectSorted(await mount(Page, { company: { id: 7 }, model: { type: 'outgoing_transfer' }, financialInstitutionBanks: companyBanks, urls: {} }))
  })

  it('Odoo settings: bank of the interest revenue account', async () => {
    const Page = (await import('@/Pages/OdooSettings/Form.vue')).default
    expectSorted(await mount(Page, { company: { id: 7 }, financialInstitutionBanks: companyBanks, interestRevenueAccounts: [], urls: {} }))
  })

  it('Cash cover statement: bank filter', async () => {
    const Page = (await import('@/Pages/Statements/CashCoverStatement/Index.vue')).default
    const banks = companyBanks.map((b) => ({ value: b.id, name: b.name }))
    expectSorted(await mount(Page, { company: { id: 7 }, instrumentTypes: [], banks, currencies: [], urls: {} }))
  })

  it('LGs by bank name: banks loaded for the currency', async () => {
    window.axios.get = vi.fn(async () => ({ data: { banks: Object.fromEntries(companyBanks.map((b) => [b.id, b.name])) } }))
    const Page = (await import('@/Pages/Statements/LgByBankName/Index.vue')).default
    const root = await mount(Page, { company: { id: 7 }, currencies: { EGP: 'EGP' }, selectedCurrency: 'EGP', urls: { banksByCurrency: '/b' } })
    await tick(4)
    expectSorted(root)
  })

  it('LC settlement: From Bank starts on the first bank by name', async () => {
    const Page = (await import('@/Pages/LcSettlementInternalMoneyTransfer/Form.vue')).default
    const root = await mount(Page, { company: { id: 7 }, model: null, currencies: [], financialInstitutionBanks: companyBanks, accountTypes: [], urls: {} })
    expectSorted(root)
    const select = [...root.querySelectorAll('select')].find((s) => [...s.options].some((o) => o.textContent.trim() === 'QNB Alahli'))
    expect(select.options[select.selectedIndex].textContent.trim()).toBe('Arab Bank PLC')
  })

  it('Cash status dashboard: bank movement picks the first bank by name', async () => {
    const Page = (await import('@/Pages/Dashboard/CashStatus.vue')).default
    const root = await mount(Page, {
      company: { id: 7 },
      selectedCurrencies: ['EGP'],
      mainFunctionalCurrency: 'EGP',
      overdraftTypeLabels: {},
      allCleanOverdraftBanks: companyBanks,
      hasCleanOverdraft: { EGP: true },
      totalRoomForEachCleanOverdraftId: {},
      cleanOverdraftCardData: {},
      overdraftAccountTypeIds: {},
      details: {},
    })
    await tick(4)
    expectSorted(root)
    const select = [...root.querySelectorAll('select')].find((s) => [...s.options].some((o) => o.textContent.trim() === 'QNB Alahli'))
    expect(select.options[select.selectedIndex].textContent.trim()).toBe('Arab Bank PLC')
  })
})
