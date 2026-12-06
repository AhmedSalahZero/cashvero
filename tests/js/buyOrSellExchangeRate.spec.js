// @vitest-environment jsdom
/** The currency exchange form keeps the exchange rate to 10 decimals, the precision of the saved column. */
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ctx, mount, reset, tick, type } from './helpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { setup: (_, { slots }) => () => slots.default() } }))

import Form from '@/Pages/BuyOrSellCurrencies/Form.vue'

async function openForm() {
  window.axios = { get: vi.fn(async () => ({ data: {} })) }
  return mount(Form, {
    company: { id: 1 }, mode: 'create', locale: 'en',
    allTypes: { 'safe-to-safe': 'Safe To Safe' }, currencies: { EGP: 'EGP', USD: 'USD' },
    financialInstitutionBanks: [], accountTypes: [], branches: [], model: null,
    submitUrl: '/store', backUrl: '/back',
    getBranchesForCurrencyUrl: '/branches', getBankBalanceUrl: '/bank', getCashSafeBalanceUrl: '/safe',
  })
}

const rateInput = (root) => root.querySelector('input[placeholder="e.g. 53 or =1/53"]')
const sellInput = (root) => root.querySelector('input[type="number"][step="0.01"]')
const buyInput = (root) => rateInput(root).closest('.cvr-form-grid-3').querySelector('input[readonly]')

async function enterRate(root, value) {
  await type(rateInput(root), value)
  rateInput(root).dispatchEvent(new Event('blur'))
  await tick()
}

describe('buy or sell currencies exchange rate', () => {
  beforeEach(() => reset())

  it('keeps a formula result to 10 decimals', async () => {
    const root = await openForm()
    await enterRate(root, '=1/13')
    expect(rateInput(root).value).toBe('0.0769230769')
  })

  it('works out the buy amount from the full rate', async () => {
    const root = await openForm()
    await type(sellInput(root), '13000')
    await enterRate(root, '=1/13')
    expect(buyInput(root).value).toBe('1000')
  })

  it('sends the full rate to the server', async () => {
    const root = await openForm()
    await type(sellInput(root), '13000')
    await enterRate(root, '=1/13')
    root.querySelector('form').dispatchEvent(new Event('submit'))
    await tick()
    const call = ctx.calls.find((c) => c.method === 'post')
    expect(call.data.exchange_rate).toBe(0.0769230769)
    expect(call.data.currency_to_buy_amount).toBe(1000)
  })

  it('leaves short rates as they were typed', async () => {
    const root = await openForm()
    await enterRate(root, '49.72')
    expect(rateInput(root).value).toBe('49.72')
    await enterRate(root, '=1/4')
    expect(rateInput(root).value).toBe('0.25')
  })

  it('shows a very small rate as a plain number', async () => {
    const root = await openForm()
    await enterRate(root, '=1/20000000')
    expect(rateInput(root).value).toBe('0.00000005')
  })
})
