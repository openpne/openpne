(() => {
    // Starts the administrator's bar where the header's logo or site name starts, whatever the skin or theme puts there.
    const bar = document.getElementById('opAdminBar');
    const header = document.getElementById('Header');
    if (bar && header) {
        const align = () => {
            const logo = header.querySelector('#logo, .brand');
            if (!logo) {
                bar.removeAttribute('data-aligned');
                return;
            }
            const box = logo.getBoundingClientRect();
            const style = getComputedStyle(logo);
            const left = box.left + window.scrollX + parseFloat(style.borderLeftWidth) + parseFloat(style.paddingLeft);
            bar.style.setProperty('--x', `${Math.max(0, Math.round(left))}px`);
            bar.setAttribute('data-aligned', '');
        };
        align();
        window.addEventListener('load', align);
        if ('ResizeObserver' in window) new ResizeObserver(align).observe(header);
        else window.addEventListener('resize', align);
    }

    // A skin colours links, not buttons: the settings row that shows the bar again takes the colour of the link above it.
    const link = document.querySelector('#pageNav_admin a');
    const button = document.querySelector('#pageNav_adminBar button');
    if (link && button) {
        const style = getComputedStyle(link);
        button.style.color = style.color;
        button.style.textDecorationLine = style.textDecorationLine;
    }
})();
