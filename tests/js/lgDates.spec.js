// LG issuance forms — the earliest Renewal Date the date picker offers (run: npm test)
// Location: resources/js/Pages/LetterOfGuaranteeIssuance/lgDates.js
//
// The server is what refuses a bad Renewal Date (App\Rules\LgRenewalDateOrderRule, tests in
// tests/Feature/LetterOfGuarantee). This only keeps the picker from offering days the server will
// refuse: strictly after the Issuance Date, and for an Advance Payment LG with an Activation Date,
// strictly after that too. Every other type ignores a stale Activation Date, like the server.
//
// vitest.config.js runs this in Africa/Cairo, which has daylight saving that starts at midnight, so
// the "day after" must be plain calendar arithmetic — never a local-time Date.
import { describe, expect, it } from 'vitest'
import { dayAfter, minRenewalDate } from '@/Pages/LetterOfGuaranteeIssuance/lgDates.js'

describe('dayAfter', () => {
  it.each([
    ['an ordinary day', '2026-01-10', '2026-01-11'],
    ['a month end', '2026-01-31', '2026-02-01'],
    ['the end of a 30-day month', '2026-04-30', '2026-05-01'],
    ['a year end', '2025-12-31', '2026-01-01'],
    ['the end of February', '2026-02-28', '2026-03-01'],
    ['the end of February in a leap year', '2028-02-28', '2028-02-29'],
    ['the leap day', '2028-02-29', '2028-03-01'],
    ['the day Cairo clocks go forward (they skip midnight)', '2026-04-23', '2026-04-24'],
    ['the day after Cairo clocks go forward', '2026-04-24', '2026-04-25'],
    ['the day Cairo clocks go back', '2026-10-29', '2026-10-30'],
    ['a year below 100', '0099-12-31', '0100-01-01'],
  ])('%s', (_name, date, expected) => {
    expect(dayAfter(date)).toBe(expected)
  })

  it.each([
    ['nothing', undefined],
    ['null', null],
    ['an empty string', ''],
    ['text', 'not-a-date'],
    ['a slash date', '10/01/2026'],
    ['a date with a time', '2026-01-10T00:00:00'],
    ['a day that does not exist', '2026-02-30'],
    ['month 13', '2026-13-01'],
    ['the last day the picker can show', '9999-12-31'],
  ])('is undefined for %s', (_name, date) => {
    expect(dayAfter(date)).toBeUndefined()
  })
})

describe('minRenewalDate', () => {
  it('is the day after the issuance date', () => {
    expect(minRenewalDate('2026-01-10', null, false)).toBe('2026-01-11')
  })

  it('is the day after the activation date for an Advance Payment LG that has one', () => {
    expect(minRenewalDate('2026-01-10', '2026-04-10', true)).toBe('2026-04-11')
  })

  it('uses the later of the two if the activation date was typed before the issuance date', () => {
    expect(minRenewalDate('2026-04-10', '2026-01-10', true)).toBe('2026-04-11')
  })

  it('is the day after the issuance date for an Advance Payment LG with no activation date yet', () => {
    expect(minRenewalDate('2026-01-10', '', true)).toBe('2026-01-11')
    expect(minRenewalDate('2026-01-10', null, true)).toBe('2026-01-11')
    expect(minRenewalDate('2026-01-10', undefined, true)).toBe('2026-01-11')
  })

  it('ignores a leftover activation date on any other type', () => {
    expect(minRenewalDate('2026-01-10', '2026-04-10', false)).toBe('2026-01-11')
  })

  it('is the day after the activation date when only that one is set', () => {
    expect(minRenewalDate('', '2026-04-10', true)).toBe('2026-04-11')
  })

  it('offers no limit when no usable start date is set, so the picker is not locked', () => {
    expect(minRenewalDate('', '', true)).toBeUndefined()
    expect(minRenewalDate(undefined, undefined, false)).toBeUndefined()
    expect(minRenewalDate('not-a-date', 'not-a-date', true)).toBeUndefined()
  })

  it('crosses month and year ends', () => {
    expect(minRenewalDate('2025-12-31', null, false)).toBe('2026-01-01')
    expect(minRenewalDate('2026-01-05', '2026-01-31', true)).toBe('2026-02-01')
  })
})
