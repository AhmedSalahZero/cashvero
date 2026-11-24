// @vitest-environment jsdom
// LG issuance forms — the Renewal Date picker starts the day after the Issuance / Activation Date (run: npm test)
// Location: resources/js/Pages/LetterOfGuaranteeIssuance/{LgFacility,AgainstCd,AgainstTd,HundredPercentageCashCover}Form.vue
//
// lgDates.spec.js checks the arithmetic. This checks each of the four forms actually uses it: a typo in
// one template (a name that is not in scope there) would only show in the browser otherwise.
// The server is what refuses a bad date (tests/Feature/LetterOfGuarantee/LgRenewalDateOrder*Test.php).
import { beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./helpers.js')).inertiaMock())
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { props: ['navUrls'], render() { return this.$slots.default?.() } } }))

const { mount, reset } = await import('./helpers.js')

const FORMS = {
  'LG Facility': (await import('@/Pages/LetterOfGuaranteeIssuance/LgFacilityForm.vue')).default,
  'Against CD': (await import('@/Pages/LetterOfGuaranteeIssuance/AgainstCdForm.vue')).default,
  'Against TD': (await import('@/Pages/LetterOfGuaranteeIssuance/AgainstTdForm.vue')).default,
  '100% Cash Cover': (await import('@/Pages/LetterOfGuaranteeIssuance/HundredPercentageCashCoverForm.vue')).default,
}

const ADVANCE_PAYMENT = 'advanced-payment-lgs'
const BID_BOND = 'bid-bond'

beforeEach(() => reset())

/** Edit mode with no bank selected, so the form never calls the lookup endpoint. */
async function renewalInput(form, model) {
  const root = await mount(form, {
    mode: 'edit',
    company: { id: 1 },
    source: 'lg-facility',
    currencies: {},
    lgTypes: { [ADVANCE_PAYMENT]: 'Advance Payment', [BID_BOND]: 'Bid Bond' },
    lgCategories: {},
    commissionIntervals: {},
    financialInstitutionBanks: [],
    // The four forms take different lists for the same idea; the ones a form does not declare are ignored.
    accounts: [],
    cdAccounts: [],
    tdAccounts: [],
    feesAccounts: [],
    cdAccountTypeId: 0,
    tdAccountTypeId: 0,
    cashCoverAccountTypes: [],
    feesAccountTypes: [],
    contracts: [],
    purchaseOrders: [],
    customersWithoutContractRequirement: [],
    model: { id: 1, ...model },
    navUrls: {},
  })

  const label = [...root.querySelectorAll('label')].find((el) => el.textContent.includes('Renewal Date'))
  expect(label, 'the form has a Renewal Date field').toBeTruthy()

  return label.parentElement.querySelector('input[type="date"]')
}

describe.each(Object.entries(FORMS))('%s form', (_name, form) => {
  it('starts the Renewal Date the day after an activated Advance Payment LG was activated', async () => {
    const input = await renewalInput(form, { lg_type: ADVANCE_PAYMENT, issuance_date: '2026-01-10', activation_date: '2026-04-10' })

    expect(input.getAttribute('min')).toBe('2026-04-11')
  })

  it('starts it the day after the issuance date while an Advance Payment LG is not activated yet', async () => {
    const input = await renewalInput(form, { lg_type: ADVANCE_PAYMENT, issuance_date: '2026-01-10', activation_date: '' })

    expect(input.getAttribute('min')).toBe('2026-01-11')
  })

  it('ignores a leftover activation date on any other type', async () => {
    const input = await renewalInput(form, { lg_type: BID_BOND, issuance_date: '2026-01-10', activation_date: '2026-04-10' })

    expect(input.getAttribute('min')).toBe('2026-01-11')
  })

  it('leaves the picker unlimited until an issuance date is set', async () => {
    const input = await renewalInput(form, { lg_type: BID_BOND, issuance_date: '', activation_date: '' })

    expect(input.hasAttribute('min')).toBe(false)
  })
})
