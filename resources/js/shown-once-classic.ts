import { wipeOnPageCache } from '@/lib/page-cache-wipe';

wipeOnPageCache(window, () => {
    for (const shown of document.querySelectorAll('[data-shown-once]')) {
        shown.remove();
    }
});
