/**
 * The hidden inputs that post a report's filters again, for a report
 * page reached by a POST whose Print has to post the same filters.
 *
 * Arrays become one input per value (`clients[0]`, `clients[1]`), the
 * shape Laravel reads back as an array; empty values are left out.
 *
 * @param {Object} params  the filters, as the controller handed them over
 * @returns {Array<{name: string, value: string}>}
 */
export function printFormFields(params, prefix = '') {
    const fields = [];

    for (const [key, value] of Object.entries(params || {})) {
        const name = prefix ? `${prefix}[${key}]` : key;

        if (value === null || value === undefined) continue;

        if (typeof value === 'object') {
            fields.push(...printFormFields(value, name));
        } else {
            fields.push({ name, value: String(value) });
        }
    }

    return fields;
}
