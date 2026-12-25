let putsAway = false;

/**
 * Whether the tap whose click is being heard began with a menu or a picker open, which it is there to put away.
 * By the click the menu is gone, and with it the shield it held over the page, so what lies beneath hears it too.
 */
export function tapPutsAway(): boolean {
    return putsAway;
}

export function installTapPutsAway(doc: Document = document): () => void {
    const began = () => {
        putsAway = doc.querySelector('[aria-expanded="true"]') !== null;
    };
    // A click made by a key or by assistive technology has no press of its own, and must not inherit the last one's answer.
    const over = () => {
        setTimeout(() => {
            putsAway = false;
        });
    };
    doc.addEventListener('pointerdown', began, true);
    doc.addEventListener('click', over, true);

    return () => {
        doc.removeEventListener('pointerdown', began, true);
        doc.removeEventListener('click', over, true);
        putsAway = false;
    };
}
