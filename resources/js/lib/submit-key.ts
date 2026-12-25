/**
 * Ctrl+Enter (⌘Enter) sends the form that is being written in, where Enter alone begins a line or goes on to the next field.
 */

const WRITTEN_IN = 'textarea, select, [contenteditable="true"], input:not([type="button"], [type="submit"], [type="reset"], [type="file"])';

/**
 * What the form would be sent with. A compose sheet's button stands outside the form it names; one that sends by its
 * own press, in a form with several ways to be sent, is marked `data-submit-key`.
 */
function submitters(form: HTMLFormElement): HTMLButtonElement[] {
    return [...form.elements].filter((control): control is HTMLButtonElement => control instanceof HTMLButtonElement && (control.type === 'submit' || control.hasAttribute('data-submit-key')));
}

function submitByKey(event: KeyboardEvent): void {
    // keyCode 229: some browsers say so in place of isComposing on the key that settles a conversion.
    if (event.key !== 'Enter' || event.ctrlKey === event.metaKey || event.shiftKey || event.altKey || event.isComposing || event.keyCode === 229) {
        return;
    }
    const field = event.target instanceof Element ? event.target.closest(WRITTEN_IN) : null;
    // An open list of names answers the key as it does Enter: sent now, the name would mention nobody.
    if (field?.hasAttribute('aria-activedescendant')) {
        return;
    }
    const form = field?.closest('form');
    const buttons = form ? submitters(form) : [];
    if (!form || buttons.length === 0) {
        return;
    }
    // Before the field hears it: the editor would take the key for a line break.
    event.preventDefault();
    event.stopPropagation();
    // The buttons know when there is nothing to send, and when it is already on its way.
    const button = buttons.find((one) => !one.disabled);
    if (!button || event.repeat) {
        return;
    }
    if (button.type === 'submit') {
        form.requestSubmit(button);
    } else {
        button.click();
    }
}

export function installSubmitKey(doc: Document = document): () => void {
    doc.addEventListener('keydown', submitByKey, true);

    return () => doc.removeEventListener('keydown', submitByKey, true);
}

/** The key as this device's keyboard has it. */
export function submitKeyName(): string {
    return /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘+Enter' : 'Ctrl+Enter';
}
