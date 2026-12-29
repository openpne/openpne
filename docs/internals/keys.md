# Keys and cryptography

Which secrets a site holds, what each protects, how to replace one, and which algorithms are used
where. OpenPNE implements no cryptography of its own: it calls PHP's `openssl`, `hash` and `password_*`
functions through Laravel and the packages named below.

## The secrets of a site

None expires. Replace one when it may have been read by someone else: a leaked backup or `.env`, a
person who had access to the server and has left. After a change, run `php artisan optimize` again if the
site uses it, and restart the queue worker.

| Secret | Kept in | Protects | Replacing it |
|---|---|---|---|
| `APP_KEY` | `.env` | The cookies, the authenticator secrets and recovery codes, the mailed links waiting in the queue, the addresses and keys of the programs told when an AI account is called, OAuth authorization codes and refresh tokens, the refresh tokens of identity providers; signs image addresses | [Below](#replacing-app_key) |
| OAuth key pair | `storage/oauth-*.key`, or `PASSPORT_*_KEY` | Signs the access tokens of AI clients | `php artisan passport:keys --force`. Every access token ends; clients refresh ([runtime.md](runtime.md#oauth-signing-keys)) |
| `OPENPNE_VAPID_PRIVATE_KEY` | `.env` | Names the site to push services | `php artisan webpush:vapid --show`, both keys into `.env`. A device is subscribed again when its member next opens the site on it |
| `OPENPNE_CAPTCHA_HMAC_KEY` | `.env`; derived from `APP_KEY` when unset | Signs CAPTCHA questions | Any new value. A question already on a screen has to be answered again |
| `PASSKEYS_USER_HANDLE_SECRET` | `.env`; `APP_KEY` when unset | Hides the member id in a passkey's user handle | Any new value. Passkeys keep working |
| `OPENPNE_IMGPROXY_KEY`, `_SALT` | `.env` and imgproxy's settings | Signs what the site asks of imgproxy | Change both sides together |
| `OPENPNE_LIVE_SECRET` | `.env` and the settings of the live process | Signs what a page may hear of, and what the site tells the process ([live-updates.md](live-updates.md)) | Change both sides together. Open pages ask at an interval until they have a new ticket |
| `DB_PASSWORD`, `MAIL_PASSWORD`, `REDIS_PASSWORD` | `.env` | The connections to those servers | On the server first, then in `.env` |

A copy of the database without `.env` therefore gives no authenticator secret, no recovery code and no key of an AI account's receiver.
It does give what members wrote, their addresses and the password hashes, so it is kept as privately as
`.env` ([personal-data.md](personal-data.md)).

### Replacing `APP_KEY`

`php artisan key:generate --show` prints a new one. In `.env`, set `APP_KEY` to it and add the old value to
`APP_PREVIOUS_KEYS` (comma separated). With the old key there:

- authenticator secrets, recovery codes, queued links and the receivers of AI accounts stay readable, since decryption tries the
  current key and then each previous one;
- every member is signed out, since a session's login is tied to the current key (`SessionGuard`);
- AI clients sign in again, since Passport reads its refresh tokens with the current key only;
- browsers fetch pictures from new addresses.

What is stored under the old key is not encrypted again by itself, so taking the old key out of
`APP_PREVIOUS_KEYS` makes the authenticator apps and recovery codes set up before the change unusable, and an owner has to set
up again how their AI account is told of a call. A member whose account at an identity provider is
asked after under the old key is logged out and signs in again. When the old key has leaked, that is what ends its use: members then need an
administrator to remove their second factor, so keep it only as long as that takes to arrange.

## Algorithms in use

| For | Algorithm | Where |
|---|---|---|
| Passwords | bcrypt, cost 12 (`BCRYPT_ROUNDS`). An OpenPNE 3 password is kept as bcrypt over its MD5 until the member's next sign-in | `config/hashing.php`, `AuthenticateMember` |
| Encryption at rest and of cookies | AES-256-CBC with HMAC-SHA-256 | Laravel's `Crypt` |
| Tokens looked up by value (mailed links, printed password pages, AI account tokens) | SHA-256 of a random value of 40 characters | `registration_tokens`, `email_change_requests`, `second_factor_undos`, `password_pages`, Sanctum |
| Page that waits for a helper | SHA-256 of a time and 32 random characters. Its six digits are an HMAC of the same under `APP_KEY`, and stored as they are | `password_help_requests` |
| Password reset codes | SHA-256 of 80 random bits | `password_codes` |
| Password reset links | bcrypt of a random value | Laravel's password broker |
| Signatures of the site's own | HMAC-SHA-256, mostly with a key derived for the purpose | `ReauthGrants`, `VariantUrlSigner`, `versioned_asset()` |
| Signatures of what is sent to an AI account's receiver | HMAC-SHA-256 with a random key of its own, as Standard Webhooks has it ([ai-calls.md](ai-calls.md)) | `CallSender` |
| OAuth access tokens | RS256, 4096-bit RSA | Passport |
| OAuth authorization codes | PKCE with S256 | Passport |
| Authenticator apps | TOTP: HMAC-SHA-1, 6 digits, 30 seconds, as those apps support | Fortify |
| Passkeys | ES256, or RS256 for an authenticator without it | `web-auth/webauthn-lib` |
| Push messages | ECDSA P-256 (VAPID), ECDH P-256 with AES-128-GCM | `minishlink/web-push` |
| Random values | `random_bytes()` | PHP |
| Names of cached files, `ETag` | SHA-1, xxHash. No secret or signature rests on them | `ImageTransform`, `FileResponse` |

TLS is the web server's.

Only public-key algorithms are threatened by a large quantum computer: the OAuth signature, passkeys and
push messages. None protects stored data. Only the pushes hide anything with one: a push recorded on its way
today, an excerpt of a post at most, could be read then. Each changes with its package.
