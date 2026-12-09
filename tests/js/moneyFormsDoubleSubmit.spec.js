// @vitest-environment jsdom
// Money received / money payment forms — one save per click (run: npm test)
// Location: resources/js/Pages/MoneyReceived/Form.vue, MoneyReceived/DownPaymentForm.vue,
//           MoneyPayment/Form.vue, MoneyPayment/DownPaymentForm.vue
//
// On a slow connection a user pressed Save 12 times and got 12 identical receipts
// (MR/CIB/2026/11/00007 to 00018). Save now stays off while the request is on its way.
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { render() { return this.$slots.default?.() } } }))

const { button, click, ctx, mount, reset, tick } = await import('./helpers.js')

const pages = {
  'MoneyReceived/Form': (await import('@/Pages/MoneyReceived/Form.vue')).default,
  'MoneyReceived/DownPaymentForm': (await import('@/Pages/MoneyReceived/DownPaymentForm.vue')).default,
  'MoneyPayment/Form': (await import('@/Pages/MoneyPayment/Form.vue')).default,
  'MoneyPayment/DownPaymentForm': (await import('@/Pages/MoneyPayment/DownPaymentForm.vue')).default,
}

const urls = { store: '/7/store', update: '/7/update' }

const props = (model = null) => ({
  company: { id: 7 },
  model,
  customers: [],
  suppliers: [],
  partnerTypes: [],
  moneyTypes: [],
  currencies: [],
  receivingCurrencies: [],
  paymentCurrencies: [],
  selectedBranches: [],
  selectedBanks: [],
  financialInstitutionBanks: [],
  accountTypes: [],
  urls,
})

const saves = () => ctx.calls.filter((c) => c.url === urls.store || c.url === urls.update)

beforeEach(() => {
  reset()
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 200, text: async () => '{}', json: async () => ({}) })))
})

describe.each(Object.keys(pages))('%s', (name) => {
  it('sends one save when Save is pressed again before the answer comes back', async () => {
    const root = await mount(pages[name], props())

    const save = button(root, 'Save')
    await click(save)
    await click(save)
    await click(save)

    expect(saves()).toHaveLength(1)
    expect(saves()[0].method).toBe('post')
    expect(save.disabled).toBe(true)
    expect(save.textContent).toContain('Saving...')
  })

  it('turns Save back on when the request ends, so a failed save can be sent again', async () => {
    const root = await mount(pages[name], props())

    await click(button(root, 'Save'))
    saves()[0].options.onFinish()
    await tick()

    expect(button(root, 'Save').disabled).toBe(false)
    await click(button(root, 'Save'))
    expect(saves()).toHaveLength(2)
  })
})
