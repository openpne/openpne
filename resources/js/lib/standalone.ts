/** Whether the site runs as an installed app, which shows no address bar. iOS reports it through the display-mode query and the legacy `navigator.standalone`. */
export function isStandalone(): boolean {
    const nav = navigator as Navigator & { standalone?: boolean };

    return nav.standalone === true || window.matchMedia('(display-mode: standalone)').matches;
}
