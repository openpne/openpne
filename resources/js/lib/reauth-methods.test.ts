import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { noMethodReason, usableMethods, type ReauthMethod, type ReauthState } from './reauth-methods.ts';

const base: ReauthState = { password: true, totp: false, totpPaused: false, passkey: false, recoveryCodes: false };

test('the password alone is offered only to a member without a second factor', () => {
    assert.deepEqual(usableMethods(base, true), ['password']);
    assert.deepEqual(usableMethods({ ...base, totp: true }, true), ['totp']);
});

test('a usable passkey comes first and recovery codes need a second factor', () => {
    assert.deepEqual(usableMethods({ ...base, totp: true, passkey: true, recoveryCodes: true }, true), ['passkey', 'totp', 'recovery']);
    assert.deepEqual(usableMethods({ ...base, passkey: true, recoveryCodes: true }, false), ['recovery']);
});

test('paused authenticator codes leave nothing without recovery codes, and say why', () => {
    const paused = { ...base, totp: true, totpPaused: true };
    assert.deepEqual(usableMethods(paused, true), []);
    assert.equal(noMethodReason(paused, true), 'totp-paused');
    assert.equal(noMethodReason({ ...base, passkey: true }, false), 'passkey-unsupported');
});

test('a device that can use passkeys is offered what the server table lists', () => {
    const table: { state: ReauthState; purpose?: 'mfa-recovery-codes'; methods: ReauthMethod[] }[] = JSON.parse(
        readFileSync(new URL('./reauth-methods.table.json', import.meta.url), 'utf8'),
    );

    assert.equal(table.length, 48);
    for (const { state, purpose, methods } of table) {
        assert.deepEqual(usableMethods(state, true, purpose), methods, JSON.stringify({ state, purpose }));
        if (state.password) {
            const elsewhere: ReauthState = { ...state, password: false, external: { providers: [{ key: 'google', name: 'Google' }], confirmed: null } };
            assert.deepEqual(usableMethods(elsewhere, true, purpose), methods, 'an account elsewhere in its place');
        }
    }
});

test('new recovery codes take no recovery code, and a passkey-only member needs a device that can use one', () => {
    const passkeyOnly = { ...base, passkey: true, recoveryCodes: true };
    assert.deepEqual(usableMethods(passkeyOnly, false, 'mfa-recovery-codes'), []);
    assert.equal(noMethodReason(passkeyOnly, false, 'mfa-recovery-codes'), 'passkey-needed');
    assert.equal(noMethodReason({ ...base, totp: true, totpPaused: true, passkey: true }, true, 'mfa-recovery-codes'), 'codes-paused');
});
