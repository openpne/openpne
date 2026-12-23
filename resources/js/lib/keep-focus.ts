/**
 * A control that disables itself while its request runs loses the focus, and the browser does not
 * give it back: the next Space or arrow key then scrolls the page instead of reaching the control.
 */

type Control = HTMLButtonElement | HTMLInputElement | HTMLSelectElement;

const CONTROL = 'button, select, input:is([type="checkbox"], [type="radio"])';

/** The control that had the focus last, until the reader moves on. */
let held: Control | null = null;
let heldByKeyboard = false;

/** Nothing has the focus, or a disabled control still does, as in Firefox. */
function focusIsLost(doc: Document): boolean {
    return doc.activeElement === null || doc.activeElement === doc.body || doc.activeElement === held;
}

export function installKeepFocus(doc: Document = document): () => void {
    const letGo = () => {
        held = null;
        heldByKeyboard = false;
    };
    const focused = ({ target }: FocusEvent) => {
        letGo();
        if (target instanceof Element && target.matches(CONTROL)) {
            held = target as Control;
            heldByKeyboard = target.matches(':focus-visible');
        }
    };
    const pressed = ({ target }: PointerEvent) => {
        if (held !== null && !(target instanceof Node && (held.contains(target) || held.closest('label')?.contains(target)))) {
            letGo();
        }
    };
    const enabled = new MutationObserver((changes) => {
        if (held !== null && !held.disabled && changes.some(({ target }) => target === held) && focusIsLost(doc)) {
            held.focus({ preventScroll: true });
        }
    });

    doc.addEventListener('focusin', focused, true);
    doc.addEventListener('pointerdown', pressed, true);
    enabled.observe(doc, { subtree: true, attributes: true, attributeFilter: ['disabled'] });

    return () => {
        doc.removeEventListener('focusin', focused, true);
        doc.removeEventListener('pointerdown', pressed, true);
        enabled.disconnect();
        letGo();
    };
}

/**
 * For a form whose send button stays disabled afterwards, its field being empty again: the focus goes
 * to the field. Only after a press from the keyboard, since on a phone it would raise the on-screen one.
 */
export function focusAfterSend(field: HTMLElement | null | undefined): void {
    if (heldByKeyboard && held?.disabled === true && focusIsLost(document)) {
        field?.focus();
    }
}
