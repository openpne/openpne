/**
 * A control that disables itself while its request runs loses the focus, and the browser does not
 * give it back: the next Space or arrow key then scrolls the page instead of reaching the control.
 */

type Control = HTMLButtonElement | HTMLInputElement | HTMLSelectElement;

const CONTROL = 'button, select, input:is([type="checkbox"], [type="radio"])';

/** How long an Enter still belongs to the send it follows: a second press of the same intent. */
const SECOND_PRESS_MS = 1_000;

/** The control that had the focus last, until the reader moves on. */
let held: Control | null = null;
/** Whether the last press on it came from the keyboard. */
let heldByKeyboard = false;
/** Whether the focus about to arrive is the Tab key's. */
let tabbing = false;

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
        if (!(target instanceof Element)) {
            return;
        }
        if (target.matches(CONTROL)) {
            held = target as Control;
        } else if (tabbing && target.matches('main textarea:not(.sticky *)')) {
            // Chromium brings only the caret into view, which may stand behind the phone's bottom tabs;
            // this heeds the scroll margin every other control is focused with.
            target.scrollIntoView({ block: 'nearest' });
        }
    };
    const keyed = ({ key, target }: KeyboardEvent) => {
        tabbing = key === 'Tab';
        if (held !== null && target === held) {
            heldByKeyboard = true;
        }
    };
    const pressed = ({ target }: PointerEvent) => {
        tabbing = false;
        heldByKeyboard = false;
        if (held !== null && !(target instanceof Node && (held.contains(target) || held.closest('label')?.contains(target)))) {
            letGo();
        }
    };
    const enabled = new MutationObserver((changes) => {
        if (held !== null && !held.disabled && changes.some(({ target }) => target === held) && focusIsLost(doc)) {
            const byKeyboard = heldByKeyboard;
            held.focus({ preventScroll: true });
            heldByKeyboard = byKeyboard;
        }
    });

    doc.addEventListener('focusin', focused, true);
    doc.addEventListener('keydown', keyed, true);
    doc.addEventListener('pointerdown', pressed, true);
    enabled.observe(doc, { subtree: true, attributes: true, attributeFilter: ['disabled'] });

    return () => {
        doc.removeEventListener('focusin', focused, true);
        doc.removeEventListener('keydown', keyed, true);
        doc.removeEventListener('pointerdown', pressed, true);
        enabled.disconnect();
        tabbing = false;
        letGo();
    };
}

/**
 * For a form whose send button stays disabled afterwards, its field being empty again: the focus goes
 * to the field. Only after a press from the keyboard, since on a phone it would raise the on-screen one.
 */
export function focusAfterSend(field: HTMLElement | null | undefined): void {
    if (!field || !heldByKeyboard || held?.disabled !== true || !focusIsLost(document)) {
        return;
    }
    field.focus();

    // An Enter pressed twice, or held down, was meant for the button and would leave a line break here.
    const sentAt = performance.now();
    const swallow = (event: KeyboardEvent) => {
        if (event.key === 'Enter' && (event.repeat || performance.now() - sentAt < SECOND_PRESS_MS)) {
            event.preventDefault();
            event.stopPropagation();
        } else {
            field.removeEventListener('keydown', swallow, true);
        }
    };
    field.addEventListener('keydown', swallow, true);
}
