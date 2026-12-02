// Classic surface lane: a form holding `[data-reauth-once]` posts once, since a second post would
// carry the session id the first one's proof retires (docs/internals/security.md, "Member re-authentication").
const SENT = 'reauthSent';

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.querySelector('[data-reauth-once]') === null) {
        return;
    }
    if (form.dataset[SENT] !== undefined) {
        event.preventDefault();

        return;
    }
    form.dataset[SENT] = '';
});

// The back/forward cache brings the page back as it was left, already sent.
window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        for (const form of document.querySelectorAll<HTMLFormElement>('form[data-reauth-sent]')) {
            delete form.dataset[SENT];
        }
    }
});

export {};
