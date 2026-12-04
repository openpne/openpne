import assert from 'node:assert/strict';
import { test } from 'node:test';
import { noMethodReason, usableMethods, type ReauthState } from './reauth-methods.ts';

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
