import type { KeyboardEvent } from 'react';

const ONE_LINE = 'input:not([type="button"], [type="submit"], [type="reset"], [type="file"], [type="checkbox"], [type="radio"])';
const FIELD = 'input, select, textarea, [contenteditable="true"], [data-field-to-come]';

/**
 * The `onKeyDown` of a form that writes something to post: Enter in a one-line field goes on to the next field,
 * where the browser would send the form, half written, to everyone who reads it. Ctrl+Enter sends it (submit-key.ts).
 */
export function enterGoesOn(event: KeyboardEvent<HTMLFormElement>): void {
    const { target, currentTarget: form } = event;
    // A dialog opened from the form has a form of its own, whose keys React hands up to this one.
    if (event.key !== 'Enter' || event.defaultPrevented || event.nativeEvent.isComposing || event.keyCode === 229 || !(target instanceof HTMLInputElement) || !target.matches(ONE_LINE) || target.form !== form) {
        return;
    }
    event.preventDefault();
    if (event.repeat) {
        return;
    }
    const fields = [...form.querySelectorAll<HTMLElement>(FIELD)].filter((field) => field === target || (!field.matches(':disabled') && field.getClientRects().length > 0));
    fields[fields.indexOf(target) + 1]?.focus();
}
