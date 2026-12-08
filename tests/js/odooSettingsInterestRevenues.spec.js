// @vitest-environment jsdom
// Other Odoo Integration Settings > Interest Revenues Accounts (run: npm test)
// Location: resources/js/Pages/OdooSettings/Form.vue
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { render() { return this.$slots.default?.() } } }))
vi.mock('@/Components/FormErrorSummary.vue', () => ({ default: { render: () => null } }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (k) => k }) }))

const { button, click, lastCall, mount, reset } = await import('./helpers.js')
const Form = (await import('@/Pages/OdooSettings/Form.vue')).default

const props = (interestRevenueAccounts = []) => ({
  company: { id: 7 },
  model: null,
  financialInstitutionBanks: [{ id: 51, name: 'Bank Misr' }, { id: 52, name: 'CIB' }],
  interestRevenueAccounts,
  submitUrl: '/7/odoo-settings',
  navUrls: {},
})

beforeEach(() => reset())

describe('the interest revenues accounts', () => {
  it('offers no "All" bank: an empty row asks to select a bank', async () => {
    const root = await mount(Form, props())
    const select = root.querySelector('select')

    expect([...select.options].map((o) => o.value)).toEqual(['', '51', '52'])
    expect(select.options[0].textContent).toBe('Select Bank')
    expect(root.textContent).not.toContain('All')
  })

  it('sends an untouched empty row with an empty bank, never "all"', async () => {
    const root = await mount(Form, props())
    await click(button(root, 'Save'))

    expect(lastCall('/7/odoo-settings').data.revenues).toEqual([{ bank: '', odoo_code: '' }])
  })

  it('shows the saved rows with their banks', async () => {
    const root = await mount(Form, props([{ financial_institution_id: 52, odoo_code: '4105' }]))
    await click(button(root, 'Save'))

    expect(lastCall('/7/odoo-settings').data.revenues).toEqual([{ bank: 52, odoo_code: '4105' }])
  })

  it('keeps the rows the user typed when the save is refused', async () => {
    const root = await mount(Form, props())
    await click(button(root, 'Save'))
    const { preserveState } = lastCall('/7/odoo-settings').options

    expect(preserveState({ props: { flash: { error: 'Choose a bank for every interest revenue account.' }, errors: {} } })).toBe(true)
    expect(preserveState({ props: { flash: {}, errors: { odoo_code: 'x' } } })).toBe(true)
    expect(preserveState({ props: { flash: { success: 'Saved' }, errors: {} } })).toBe(false)
  })
})
