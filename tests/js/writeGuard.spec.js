// @vitest-environment jsdom
// One save at a time, on every screen (run: npm test)
// Location: resources/js/writeGuard.js, installed in resources/js/app.js
//
// 3S pressed Confirm twice on an LG cancellation and the cash cover was refunded twice
// (2026-11-27). The guard drops a repeat of the same save while the first one is on its way.
// These run on the real Inertia router; only the HTTP client is a stand-in that answers when told.
import { readFileSync } from 'node:fs'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', async () => {
  const helpers = await import('./helpers.js')
  const core = await import('@inertiajs/core')
  return { ...helpers.inertiaMock(), router: core.router }
})
vi.mock('@/Layouts/AppLayout.vue', () => ({ default: { props: ['navUrls'], render() { return this.$slots.default?.() } } }))

const { router, http, HttpResponseError } = await import('@inertiajs/core')
const { installWriteGuard } = await import('@/writeGuard.js')
const { button, click, mount } = await import('./helpers.js')
const Index = (await import('@/Pages/LetterOfGuaranteeIssuance/Index.vue')).default
const Result = (await import('@/Pages/Statements/BankStatement/Result.vue')).default

const sent = []
const page = (extra = {}) => ({ component: 'X', props: { errors: {}, ...extra }, url: '/148/lg', version: null, clearHistory: false, encryptHistory: false })
const ok = (p = page()) => ({ status: 200, headers: { 'x-inertia': 'true' }, data: JSON.stringify(p) })
const wait = () => new Promise((resolve) => setTimeout(resolve, 20))
const writes = (url) => sent.filter((s) => s.config.method !== 'get' && (!url || s.config.url.endsWith(url)))
const answerAll = async () => { sent.forEach((s) => s.resolve(ok())); await wait() }

beforeAll(() => {
  window.scrollTo = () => {}
  window.history.replaceState({}, '', '/148/lg')
  http.setClient({ request: (config) => new Promise((resolve, reject) => sent.push({ config, resolve, reject })) })
  router.init({ initialPage: page(), resolveComponent: () => ({}), swapComponent: async () => {}, onFlash: () => {} })
  installWriteGuard(router)
})
beforeEach(() => { sent.length = 0 })
afterEach(answerAll)

describe('the write guard', () => {
  it('is installed for the whole app', () => {
    expect(readFileSync('resources/js/app.js', 'utf8')).toMatch(/installWriteGuard\(router\)/)
  })

  it('sends a repeated save once, and the next one after the answer', async () => {
    router.post('/148/lg/1/cancel')
    router.post('/148/lg/1/cancel')
    await wait()
    expect(writes('/148/lg/1/cancel')).toHaveLength(1)

    await answerAll()
    router.post('/148/lg/1/cancel')
    await wait()
    expect(writes('/148/lg/1/cancel')).toHaveLength(2)
  })

  it('lets a different save through, so Logout works while something is saving', async () => {
    router.post('/148/lg/1/cancel')
    router.post('/logout')
    await wait()
    expect(writes('/logout')).toHaveLength(1)
  })

  it('sends the same address again when the body differs, so a second row is saved', async () => {
    router.post('/148/bs/row', { statement_id: 1, credit: 100 })
    router.post('/148/bs/row', { statement_id: 1, credit: 100 })
    router.post('/148/bs/row', { statement_id: 2, credit: 250 })
    await wait()
    // The third save interrupts the first one in the browser, as Inertia always does.
    expect(writes('/148/bs/row').map((s) => s.config.data)).toEqual([
      { statement_id: 1, credit: 100 },
      { statement_id: 2, credit: 250 },
    ])
  })

  it('sends a repeated upload once, and a different file again', async () => {
    const file = (name) => new File(['a,b'], name, { lastModified: 1 })
    router.post('/148/upload', { file: file('cheques.csv') })
    router.post('/148/upload', { file: file('cheques.csv') })
    router.post('/148/upload', { file: file('invoices.csv') })
    await wait()
    expect(writes('/148/upload').map((s) => s.config.data.get('file').name)).toEqual(['cheques.csv', 'invoices.csv'])
  })

  it('never stops page visits', async () => {
    router.get('/148/lg', { page: 2 })
    router.get('/148/lg', { page: 2 })
    await wait()
    expect(sent.filter((s) => s.config.method === 'get')).toHaveLength(2)
  })

  it('keeps the save in flight across a background reload', async () => {
    router.post('/148/lg/1/cancel')
    router.reload()
    await wait()
    router.post('/148/lg/1/cancel')
    await wait()
    expect(writes('/148/lg/1/cancel')).toHaveLength(1)
  })

  it('allows the same save again after a validation error, a network error or a server error', async () => {
    router.post('/148/x'); await wait()
    writes('/148/x')[0].resolve(ok(page({ errors: { amount: 'required' } }))); await wait()

    router.post('/148/x'); await wait()
    document.addEventListener('inertia:networkError', (e) => e.preventDefault(), { once: true })
    writes('/148/x')[1].reject(new Error('offline')); await wait()

    router.post('/148/x'); await wait()
    document.addEventListener('inertia:httpException', (e) => e.preventDefault(), { once: true })
    writes('/148/x')[2].reject(new HttpResponseError('boom', { status: 500, headers: {}, data: '<html>boom</html>' }, '/148/x')); await wait()

    router.post('/148/x'); await wait()
    expect(writes('/148/x')).toHaveLength(4)
  })

  it('forgets a save that never finished once a page is shown', async () => {
    // A visit whose onStart throws is never sent and never fires `finish`.
    const swallow = (error) => { if (error?.message !== 'onStart bug') throw error }
    process.on('unhandledRejection', swallow)
    router.post('/148/stuck', {}, { onStart: () => { throw new Error('onStart bug') } })
    await wait()
    process.off('unhandledRejection', swallow)
    router.post('/148/stuck'); await wait()
    expect(writes('/148/stuck')).toHaveLength(0)

    router.get('/148/lg'); await wait()
    sent.filter((s) => s.config.method === 'get').forEach((s) => s.resolve(ok())); await wait()

    router.post('/148/stuck'); await wait()
    expect(writes('/148/stuck')).toHaveLength(1)
  })
})

const FINAL = 'final-lgs'
const row = (id) => ({
  id, serial: 'LG-' + id, transaction_name: 'Gates', beneficiary_name: 'Bank Club', source_formatted: 'LG Facility', bank_name: 'NBE',
  lg_code: String(id), lg_amount_formatted: '151,247.80', lg_current_amount_formatted: '151,247.80', lg_currency: 'EGP',
  issuance_date_formatted: '13-11-2025', renewal_date_formatted: '13-11-2026', renewal_date: '2026-11-13', is_activated: true,
  is_advanced_payment: false, review: { is_reviewed: false }, is_running: false, is_expired: true, is_cancelled: false,
  cancel_url: `/148/lg/${id}/cancel`, back_to_running_url: `/148/lg/${id}/back`, edit_url: `/148/lg/${id}/edit`, delete_url: `/148/lg/${id}`,
})
const props = (rows) => ({
  company: { id: 148 }, canReview: false, activeLgType: FINAL, filterDates: {}, lgTypes: { [FINAL]: 'Final LGs' }, createUrls: {},
  permissions: { canCreate: false, canUpdate: true, canDelete: true, canCancel: true, canRenew: true },
  tabDataUrl: '/148/tab', tabs: { [FINAL]: { loaded: true, rows, current_page: 1, last_page: 1, total: rows.length } }, navUrls: {},
})

describe('LG Issuance list on the real router', () => {
  it('sends the cancel of letter B while the delete of letter A is on its way, and the modal does not hang', async () => {
    const root = await mount(Index, props([row(1), row(2)]))
    await click([...root.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Delete'))
    await click(button(root, 'Confirm Delete')); await wait()
    await click(button(root, 'Close'))

    await click(root.querySelectorAll('button[title="Cancel Letter"]')[1])
    await click(button(root, 'Confirm')); await wait()

    expect(writes('/148/lg/2/cancel')).toHaveLength(1)
    await answerAll()
    expect(button(root, 'Confirm')).toBeUndefined()
    root.unmount()
  })
})

describe('Bank statement result on the real router', () => {
  const statementRow = (id, date) => ({ id, date, rawDate: date, credit: 100, debit: 0, interestType: 'end_of_month', reviewedText: 'No' })

  it('saves the month-end interest of row B while row A is on its way', async () => {
    window.history.replaceState({}, '', '/148/bs')
    const root = await mount(Result, {
      company: { id: 148 }, currency: 'egp', isCurrentAccount: false, statementModelName: 'X', kpis: {},
      paginator: { data: [statementRow(1, '2026-10-31'), statementRow(2, '2026-11-30')], links: [], current_page: 1, last_page: 1 },
      urls: { updateBankStatementRowUrl: '/148/bs/row' },
    })
    const pencils = [...root.querySelectorAll('button[title="Edit End-of-Month Interest"]')]
    await click(pencils[0]); await click(button(root, 'Confirm')); await wait()
    await click(button(root, 'Close'))
    await click(pencils[1]); await click(button(root, 'Confirm')); await wait()

    expect(writes('/148/bs/row').map((s) => s.config.data.statement_id)).toEqual([1, 2])
    root.unmount()
    window.history.replaceState({}, '', '/148/lg')
  })
})
