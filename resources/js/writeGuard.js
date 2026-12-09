/**
 * The same save, once at a time, on every screen.
 *
 * A second click on Save, Confirm or Delete while the first request was still on its way sent
 * the same change twice: 3S got 12 copies of one receipt (2026-12-09) and an LG cancellation
 * that refunded its cash cover twice (2026-11-27). While a POST/PUT/PATCH/DELETE visit is in
 * flight, the same method to the same address with the same body is dropped before it is sent.
 *
 * Only the same request is dropped. Some screens save every row to one address and send the row
 * in the body (month-end interest, Send to Collection), so a different body is a different save.
 * A screen that sets its own "Saving..." flag resets it only when that save finishes, so dropping
 * a different save would also leave that screen stuck. Page visits (GET) and async visits are
 * never stopped.
 *
 * Inertia fires `finish` on success, validation error, server or network error and
 * interruption. A visit that never finishes (its onStart throws) is forgotten when the next page visit starts.
 */
// A file is the same file when its name, size and date match: a double click sends the same one.
const bodyOf = (data) => JSON.stringify(
    data instanceof FormData ? [...data.entries()] : data ?? null,
    (key, value) => (value instanceof File ? `file:${value.name}:${value.size}:${value.lastModified}` : value),
);

export function installWriteGuard(router) {
    const inFlight = new Set();
    const keyOf = (visit) => {
        if (!visit || visit.async || String(visit.method).toLowerCase() === 'get') {
            return null;
        }
        const url = visit.url instanceof URL ? visit.url : new URL(String(visit.url), window.location.href);
        return `${String(visit.method).toLowerCase()} ${url.pathname}${url.search} ${bodyOf(visit.data)}`;
    };

    router.on('before', (event) => {
        const key = keyOf(event.detail.visit);
        if (key && inFlight.has(key)) {
            return false;
        }
    });
    router.on('start', (event) => {
        const visit = event.detail.visit;
        const key = keyOf(visit);
        if (key) {
            inFlight.add(key);
        } else if (visit && !visit.async) {
            // A page visit cancels any save still in the browser, so nothing is in flight now.
            inFlight.clear();
        }
    });
    router.on('finish', (event) => {
        const key = keyOf(event.detail.visit);
        if (key) {
            inFlight.delete(key);
        }
    });
}
