/**
 * Date limits for the LG issuance forms (Facility, Against CD, Against TD, 100% Cash Cover).
 *
 * The server is what refuses a bad Renewal Date (App\Rules\LgRenewalDateOrderRule). `min` keeps the
 * date picker from offering days the server will refuse. The browser also refuses to submit the form
 * while the date is below `min` (its own validation, in its own wording and language, even for a
 * date typed by hand), so most mistakes stop before any request is sent. The server still decides
 * for everything else: other clients, the Excel import, a browser that does not enforce `min`. Its
 * message shows in the box at the top of the form.
 */

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;

/**
 * The calendar day after an ISO date (YYYY-MM-DD), or undefined for anything that is not a real date.
 *
 * Plain calendar arithmetic in UTC, not a local-time Date: Cairo has daylight saving that starts at
 * midnight, where a local "tomorrow" can land on the wrong day. Same reason todayDate() in
 * composables/today.js avoids toISOString() for "today" — that one reads the user's clock, this one
 * only moves a date it was handed.
 */
export function dayAfter(isoDate) {
    const match = ISO_DATE.exec(isoDate ?? '');
    if (!match) {
        return undefined;
    }

    const [year, month, day] = match.slice(1).map(Number);
    const next = new Date(0);
    next.setUTCFullYear(year, month - 1, day + 1);

    // setUTCFullYear rolls an impossible day over (30 Feb becomes 2 Mar): treat that as not a date.
    const check = new Date(0);
    check.setUTCFullYear(year, month - 1, day);
    if (check.getUTCMonth() !== month - 1 || check.getUTCDate() !== day || next.getUTCFullYear() > 9999) {
        return undefined;
    }

    return next.toISOString().slice(0, 10);
}

/**
 * The earliest Renewal Date worth offering: the day after the Issuance Date, and for an Advance
 * Payment LG that has an Activation Date, the day after that if it is later. Any other type keeps no
 * Activation Date, so a leftover one is ignored, like the server does.
 *
 * Returns undefined when there is no usable start date, so the `min` attribute is left off and the
 * picker is not locked before the user has filled the dates in.
 */
export function minRenewalDate(issuanceDate, activationDate, isAdvancedPayment) {
    const starts = [issuanceDate, isAdvancedPayment ? activationDate : null].filter(
        (date) => dayAfter(date) !== undefined,
    );

    if (!starts.length) {
        return undefined;
    }

    // ISO dates sort in date order as plain strings.
    return dayAfter(starts.reduce((latest, date) => (date > latest ? date : latest)));
}
