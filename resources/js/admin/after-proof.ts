import { router } from '@inertiajs/react';

/** Asks the server, as this page may have been open for long: either goes on, or to the entry, which comes back here. The operation itself is checked again. */
export const afterProof = (goOn: () => void) => router.post('/admin/members/proof', {}, { preserveState: true, preserveScroll: true, onSuccess: goOn });
