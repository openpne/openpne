<?php

use App\Files\AttachmentLimit;
use App\Files\UploadLimit;
use App\Support\ThrottleDefaults;

return [

    /*
    |--------------------------------------------------------------------------
    | Zone of the times stored so far
    |--------------------------------------------------------------------------
    |
    | Read by one migration only, which moves the times an older release stored on
    | the site's clock to UTC (docs/internals/runtime.md, "Site timezone"). Empty
    | means APP_TIMEZONE, which is right unless APP_TIMEZONE was changed or lost.
    |
    */

    'stored_timezone' => env('OPENPNE_STORED_TIMEZONE'),

    /*
    |--------------------------------------------------------------------------
    | File storage backend
    |--------------------------------------------------------------------------
    |
    | Uploaded file bytes are kept in the database `file_bin` table
    | (App\Files\DbBlobFileStorage), so a whole site is a single DB dump.
    | OPENPNE_FILES_DISK is read only to refuse any value but 'blob'.
    |
    */

    'files' => [
        'legacy_disk' => env('OPENPNE_FILES_DISK'),
        // Per-file cap for a non-picture attachment, in kilobytes; keep PHP's upload_max_filesize at or
        // above it and post_max_size above three of them (App\Files\AttachmentLimit, docs/internals/images.md).
        'max_upload_kilobytes' => (int) env('OPENPNE_FILE_MAX_UPLOAD_KB', AttachmentLimit::DEFAULT_KILOBYTES),
    ],

    /*
    |--------------------------------------------------------------------------
    | Image thumbnails
    |--------------------------------------------------------------------------
    |
    | Thumbnails are generated on demand (intervention/image) and cached on the
    | 'cache_disk' filesystem disk. 'allowed_sizes' is a whitelist of WxH targets:
    | an unlisted size is rejected (404), so a request cannot drive unbounded
    | thumbnail generation / cache growth. OpenPNE 3's default set plus the sizes
    | Modern draws from (docs/internals/images.md); every entry opens the fit and
    | the `_sq` crop (and `_a` where listed) in the file's own format and as WebP.
    |
    */

    'images' => [
        // `exif` (whether ext-exif is loaded) is set at runtime by FilesServiceProvider, not here.
        'processor' => env('OPENPNE_IMAGE_PROCESSOR', 'gd'),
        // Read only when processor is imgproxy (docs/internals/images.md, "Processing").
        'imgproxy' => [
            'url' => env('OPENPNE_IMGPROXY_URL', ''),
            'key' => env('OPENPNE_IMGPROXY_KEY', ''),
            'salt' => env('OPENPNE_IMGPROXY_SALT', ''),
            // The spool disk's path under the sidecar's IMGPROXY_LOCAL_FILESYSTEM_ROOT, trailing slash included.
            'source_prefix' => env('OPENPNE_IMGPROXY_SOURCE_PREFIX', ''),
            'timeout' => (float) env('OPENPNE_IMGPROXY_TIMEOUT', 20),
            'spool_disk' => 'image_spool',
        ],
        // Removed setting, read only so FilesServiceProvider can refuse a value that would otherwise be silently ignored.
        'legacy_driver' => env('OPENPNE_IMAGE_DRIVER'),
        'legacy_strip_metadata' => env('OPENPNE_STRIP_IMAGE_METADATA'),
        'cache_disk' => env('OPENPNE_IMAGE_CACHE_DISK', 'image_cache'),
        // Signed variant URLs answered before the framework boots; applies only on a local cache disk (docs/internals/images.md, "The fast path").
        'fast_path' => (bool) env('OPENPNE_IMAGE_FAST_PATH', true),
        // At 100, intervention/image writes a GD WebP variant lossless, several times the same rung at the default quality.
        'quality' => (int) env('OPENPNE_IMAGE_QUALITY', 85),
        // What the pickers of both surfaces re-encode on the member's device before the upload, switched off per site by
        // SnsSettingKey::ImageUploadBrowserShrink; jpeg_quality also writes a Modern area pick, switched or not (docs/internals/images.md, "Shrinking in the browser").
        'browser_shrink' => [
            // The long side of a picture that is too heavy at its own size, as most photos are.
            'max_edge' => 2560,
            // Up to this side, and passthrough_kb, a picture goes up as picked.
            'as_picked_edge' => 2048,
            // Over it, a picture that comes out no heavier than this at its own size is not scaled.
            'whole_jpeg_kb' => 1024,
            'whole_png_kb' => 2048,
            // An elongated picture (a flyer, a long screenshot) is held by its short side instead, up to the longer long side.
            'elongated_short_edge' => 1200,
            'elongated_long_edge' => 5000,
            'passthrough_kb' => 2048,
            'jpeg_quality' => 85,
        ],
        'allowed_sizes' => [
            // OpenPNE 3's default set.
            '48x48', '76x76', '120x120', '180x180', '240x320', '320x320', '600x600',
            // Modern's fit ladder, and the cell-ratio crops (3:4 and 3:2) its grid places.
            '640x640', '1200x1200', '300x400', '600x800', '300x200', '600x400',
            // The 3:1 header image (cover) on the member and group pages.
            '750x250', '1500x500',
        ],
        // The fit sizes that may be asked for animated (`_a`), a subset of the above: each costs a
        // canonical-sized file per picture (docs/internals/images.md, "Adding a size").
        'animated_sizes' => ['320x320', '640x640', '1200x1200'],
        // Largest GIF whose frames are counted to record `files.animated` (App\Files\AnimationProbe);
        // the count costs about three times the bytes in memory. Blank or non-positive is the default.
        'max_gif_walk_kilobytes' => (int) env('OPENPNE_IMAGE_MAX_GIF_WALK_KB', 0),
        // The per-side limit where the decode is in-process and for a link card's remote picture; the sidecar has no side limit.
        'max_upload_dimension' => (int) env('OPENPNE_IMAGE_MAX_DIMENSION', UploadLimit::DEFAULT_DIMENSION),
        // Largest stored image a processor will read and decode (App\Files\ImageSourceLimit); an
        // OpenPNE 3 row never met the upload rules, and a blank or 0 is the default, never no cap.
        'max_source_kilobytes' => (int) env('OPENPNE_IMAGE_MAX_SOURCE_KB', 0),
        'max_source_pixels' => (int) env('OPENPNE_IMAGE_MAX_SOURCE_PIXELS', 0),
        // Per-file cap for every image upload, in kilobytes; keep PHP's upload_max_filesize at or
        // above it (App\Files\UploadLimit, docs/internals/images.md).
        'max_upload_kilobytes' => (int) env('OPENPNE_IMAGE_MAX_UPLOAD_KB', UploadLimit::DEFAULT_KILOBYTES),
    ],

    // Minutes every scheduled task runs after its time, read raw so App\Console\ScheduleOffset can refuse a bad value.
    'schedule' => [
        'offset_minutes' => env('OPENPNE_SCHEDULE_OFFSET_MINUTES'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Surface mode (Classic / Modern)
    |--------------------------------------------------------------------------
    |
    | How this install serves the two surfaces (App\Support\SurfaceMode), read via
    | App\Support\SurfaceResolver:
    |
    |   modern_only     Modern only; the Classic surface and its admin / member
    |                   settings are hidden.
    |   classic_only    Classic only, phone clients included; the Modern surface
    |                   and its admin / member settings are hidden.
    |   classic_default Classic and Modern coexist; an undecided viewer (and the
    |                   root landing) gets Classic — the default after an OpenPNE 3 upgrade.
    |   modern_default  Classic and Modern coexist; an undecided viewer gets Modern.
    |
    | This value is only the ABSENT-ROW fallback: sns_settings is the authoritative
    | store (SnsSettingKey::SurfaceMode), not a competing env tier. A fresh install
    | has no row and resolves to this — modern_only, since a new OpenPNE site has no
    | Classic heritage. The OpenPNE 3 upgrade instead writes a classic_default row
    | so a migrated site keeps its Classic look. Change a live site under Settings >
    | Basic SNS settings in the admin panel, or with `php artisan openpne:surface-mode`.
    | See docs/internals/feature-modules.md, "Surface selection".
    |
    */

    'surface_mode' => env('OPENPNE_SURFACE_MODE', 'modern_only'), // modern_only | classic_only | classic_default | modern_default

    // The diary and timeline web-public switches are admin settings
    // (SnsSettingKey::DiaryAllowWebPublic / TimelineAllowWebPublic), not env flags.

    // The site's own language, for text the site writes once for every reader (App\Support\SiteLocale).
    // The same variable app.locale starts from; that key is then rewritten per request by SetLocale.
    'site_locale' => env('APP_LOCALE', 'ja'),

    /*
    |--------------------------------------------------------------------------
    | Registration
    |--------------------------------------------------------------------------
    |
    | 'token_ttl_minutes' is how long an emailed registration link stays valid
    | (OpenPNE 3's default registration-URL lifetime was 24h). Expiry is derived
    | from registration_tokens.created_at against this value.
    |
    */

    // Off, nothing is mailed, and members register and recover without it. Every value that
    // does not clearly say on is off (App\Support\SiteMail). config/mail.php reads it too.
    'mail_enabled' => filter_var(env('OPENPNE_MAIL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    'registration' => [
        // Who may create an account is the admin `registration_mode` setting (App\Support\SnsSettingKey),
        // not env: 'invite' (the fail-closed default) and 'closed' both 404 the open /register entry;
        // only 'open' exposes it, behind the CAPTCHA.
        'token_ttl_minutes' => (int) env('OPENPNE_REGISTRATION_TOKEN_TTL_MINUTES', 1440),
        // Minimum seconds between opening the registration form and submitting it; a faster submit is
        // treated as a script and silently dropped. Even with autofill a person takes longer; tune
        // down if it ever rejects real users.
        'min_form_seconds' => (int) env('OPENPNE_REGISTRATION_MIN_FORM_SECONDS', 2),
    ],

    'email_change' => [
        // How long an emailed email-change confirmation link stays valid. Changing the login identifier
        // is a sensitive credential operation, so the default stays within OWASP's "rarely more than an
        // hour" guidance for such links — deliberately not the 24h registration TTL (an
        // onboarding/OpenPNE 3-parity case). Expiry is derived from email_change_requests.created_at
        // against this value.
        'token_ttl_minutes' => (int) env('OPENPNE_EMAIL_CHANGE_TOKEN_TTL_MINUTES', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Password policy
    |--------------------------------------------------------------------------
    |
    | 'blocklist' gates the guessability checks that the length policy layers on
    | (App\Providers\AppServiceProvider): the bundled common-password blocklist
    | and the context-word check (site name / email local part / member name /
    | admin username). It defaults on; a dev environment can opt out. The minimum
    | length and the 72-byte bcrypt cap always apply. See docs/internals/security.md.
    |
    */

    'password' => [
        'blocklist' => (bool) env('OPENPNE_PASSWORD_BLOCKLIST', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Login abuse
    |--------------------------------------------------------------------------
    |
    | After this many failed logins from one IP (within the window) the login form
    | requires the CAPTCHA — a soft escalation, never a lockout, so it cannot be
    | weaponised to lock a member out. Complements the per-(email, IP) login rate
    | limiter (FortifyServiceProvider), which a single IP spraying many addresses
    | slips past. A sign-in takes off the failures for its own account only. Has no
    | effect when the CAPTCHA is disabled.
    |
    */

    'login' => [
        'captcha_after_failures' => (int) env('OPENPNE_LOGIN_CAPTCHA_AFTER_FAILURES', 5),
        'failure_window_minutes' => (int) env('OPENPNE_LOGIN_FAILURE_WINDOW_MINUTES', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Write-action throttling
    |--------------------------------------------------------------------------
    |
    | Per-minute caps on the content-posting and mail-triggering member writes,
    | applied by the named limiters in App\Providers\AppServiceProvider. Each
    | limiter has two limbs: the per-member cap is the primary control; the
    | per-IP cap (set 2-3x looser) bounds multi-account abuse from one address.
    | Any limb set to 0 is disabled — set the per-IP limb to 0 behind a shared
    | NAT / proxy where many members share an address. The values are
    | deliberately loose: tuning waits until the security event log surfaces 429s.
    |
    */

    'throttle' => [
        'posting' => (int) env('OPENPNE_THROTTLE_POSTING', ThrottleDefaults::POSTING),
        'posting_ip' => (int) env('OPENPNE_THROTTLE_POSTING_IP', 60),
        // The Markdown preview endpoint fires per keystroke-batch, so it is capped looser than a post.
        'preview' => (int) env('OPENPNE_THROTTLE_PREVIEW', 60),
        'preview_ip' => (int) env('OPENPNE_THROTTLE_PREVIEW_IP', 120),
        // The @mention picker is keystroke-driven (debounced) like the preview, so it shares its cap.
        'mention_search' => (int) env('OPENPNE_THROTTLE_MENTION_SEARCH', 60),
        'mention_search_ip' => (int) env('OPENPNE_THROTTLE_MENTION_SEARCH_IP', 120),
        'direct_message' => (int) env('OPENPNE_THROTTLE_DIRECT_MESSAGE', ThrottleDefaults::DIRECT_MESSAGE),
        'direct_message_ip' => (int) env('OPENPNE_THROTTLE_DIRECT_MESSAGE_IP', 30),
        'friend' => (int) env('OPENPNE_THROTTLE_FRIEND', 15),
        'friend_ip' => (int) env('OPENPNE_THROTTLE_FRIEND_IP', 40),
        'group' => (int) env('OPENPNE_THROTTLE_GROUP', 15),
        'group_ip' => (int) env('OPENPNE_THROTTLE_GROUP_IP', 40),
        // Pending requests one member may open toward the same member, group or nominee per 24
        // hours, so withdrawing and re-sending cannot keep notifying them (App\Support\RequestRepeatLimit).
        'request_repeat' => (int) env('OPENPNE_THROTTLE_REQUEST_REPEAT', 3),
        // A reaction is a tap, and catching up on a room is a run of them, so it is capped looser
        // than a post: it adds no message, and mails and pushes to nobody.
        'reaction' => (int) env('OPENPNE_THROTTLE_REACTION', ThrottleDefaults::REACTION),
        'reaction_ip' => (int) env('OPENPNE_THROTTLE_REACTION_IP', 120),
        // The reactor list is read whenever a chip's tip has stayed open a moment, so a member reads
        // it more often than they react.
        'reaction_read' => (int) env('OPENPNE_THROTTLE_REACTION_READ', 120),
        'reaction_read_ip' => (int) env('OPENPNE_THROTTLE_REACTION_READ_IP', 240),
        // A search can read a whole table.
        'search' => (int) env('OPENPNE_THROTTLE_SEARCH', ThrottleDefaults::SEARCH),
        'search_ip' => (int) env('OPENPNE_THROTTLE_SEARCH_IP', 60),
        // The MCP endpoint, in two layers that answer different questions: `mcp` is what one token
        // may spend and `mcp_ip` is how often an address may be refused for its token, so the per-IP one runs
        // ahead of authentication (App\Http\Middleware\ThrottleMcpByIp).
        'mcp' => (int) env('OPENPNE_THROTTLE_MCP', ThrottleDefaults::MCP),
        'mcp_ip' => (int) env('OPENPNE_THROTTLE_MCP_IP', ThrottleDefaults::MCP_IP),
        // The unauthenticated OAuth endpoints, in their own buckets so a client's token refreshes and
        // registrations never spend the `/mcp` budget of the same address. A hosted client reaches
        // the site from a few shared addresses, so one bucket serves all of its users.
        'oauth_token_ip' => (int) env('OPENPNE_THROTTLE_OAUTH_TOKEN_IP', 120),
        'oauth_register_ip' => (int) env('OPENPNE_THROTTLE_OAUTH_REGISTER_IP', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | CAPTCHA
    |--------------------------------------------------------------------------
    |
    | Bot challenge on the auth entries (OpenPNE 3 shipped one on by default; this
    | is the parity replacement). Whether it is enforced is the admin `captcha_enabled`
    | setting (App\Support\SnsSettingKey, fail-closed default on); the keys below only
    | configure the driver. The default driver is self-hosted ALTCHA proof-of-work
    | (PBKDF2/SHA-256) — no third-party calls, no per-site keys. The HMAC key defaults
    | to one derived from APP_KEY, so a stock install needs no extra secret. cost ×
    | max_number sets the client work; tune for the UX you want.
    |
    */

    'captcha' => [
        'driver' => env('OPENPNE_CAPTCHA_DRIVER', 'altcha'),
        'hmac_key' => env('OPENPNE_CAPTCHA_HMAC_KEY'),
        'altcha' => [
            'cost' => (int) env('OPENPNE_CAPTCHA_ALTCHA_COST', 10000),
            'max_number' => (int) env('OPENPNE_CAPTCHA_ALTCHA_MAX_NUMBER', 100),
            'expires_seconds' => (int) env('OPENPNE_CAPTCHA_ALTCHA_EXPIRES_SECONDS', 600),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Transport security
    |--------------------------------------------------------------------------
    |
    | 'force_https' makes the app generate https:// URLs and mark the session
    | cookie Secure, regardless of how the request reached PHP. It defaults on in
    | production so a deployment behind a TLS-terminating proxy never emits http
    | links or non-secure cookies; a dev/HTTP environment can opt out. Trusting
    | that proxy's forwarded headers is configured separately (TRUSTED_PROXIES,
    | see docs/internals/runtime.md).
    |
    | 'operator_raw_html' lets administrators publish raw HTML (page inserts,
    | footer, banners, information and free-area gadgets, and where their
    | format says HTML the Modern home's notice, the login message and the
    | policies) instead of Markdown.
    | It is the host's decision, so it is not a setting an administrator can
    | change. See docs/internals/security.md.
    |
    | 'operator_jquery' has Classic load the bundled jQuery ahead of that HTML,
    | for scripts written against OpenPNE 3, which loaded it on every page. It
    | does nothing unless 'operator_raw_html' is on.
    |
    | 'admin_two_factor_required' keeps the admin panel closed to an administrator
    | holding neither an authenticator app nor a passkey. The host's decision too.
    | See docs/internals/administrators.md.
    |
    */

    'security' => [
        'force_https' => (bool) env('OPENPNE_FORCE_HTTPS', env('APP_ENV') === 'production'),
        'operator_raw_html' => (bool) env('OPENPNE_OPERATOR_RAW_HTML', false),
        'operator_jquery' => (bool) env('OPENPNE_OPERATOR_JQUERY', false),
        'admin_two_factor_required' => (bool) env('OPENPNE_ADMIN_REQUIRE_TWO_FACTOR', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signing in through an access proxy
    |--------------------------------------------------------------------------
    |
    | A proxy in front of the site that signs people in, such as Cloudflare
    | Access, adds a signed header (a JWT) naming who it let through. With
    | 'issuer' and 'audience' both set, the site signs in the member who has
    | that address. The host's decision: whoever sets these decides who may be
    | anyone. See docs/internals/security.md.
    |
    | 'header', 'keys_url' and 'logout_url' default to Cloudflare Access's; a
    | blank 'keys_url' is read as its place under the issuer.
    |
    */

    'proxy_sign_in' => [
        'issuer' => env('OPENPNE_PROXY_SIGN_IN_ISSUER'),
        'audience' => env('OPENPNE_PROXY_SIGN_IN_AUDIENCE'),
        'header' => env('OPENPNE_PROXY_SIGN_IN_HEADER', 'Cf-Access-Jwt-Assertion'),
        'keys_url' => env('OPENPNE_PROXY_SIGN_IN_KEYS_URL'),
        'logout_url' => env('OPENPNE_PROXY_SIGN_IN_LOGOUT_URL', '/cdn-cgi/access/logout'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signing in with an account elsewhere
    |--------------------------------------------------------------------------
    |
    | OpenID Connect providers members may sign in with, named in
    | OPENPNE_SIGN_IN_PROVIDERS and each set by OPENPNE_SIGN_IN_{NAME}_*. The
    | host's decision: whoever names a provider decides who may be anyone.
    | 'google' and 'line' need only the client. See docs/installing.md, "Sign in
    | with Google or another account".
    |
    | 'owns_addresses' lets the address a provider gives say who the member is,
    | with nothing connected first: only for one that hands its addresses out
    | itself, such as an organization's own. 'registers' lists the domains of
    | those addresses whose people become members by signing in, '*' for any.
    |
    | 'external_sign_in_only' leaves signing in to these providers alone: no
    | password, no passkey as the first step.
    |
    */

    'external_sign_in_only' => env('OPENPNE_SIGN_IN_EXTERNAL_ONLY', false),

    'sign_in_providers' => (static function (): array {
        $providers = [];
        foreach (array_filter(array_map(trim(...), explode(',', strtolower((string) env('OPENPNE_SIGN_IN_PROVIDERS'))))) as $key) {
            $named = 'OPENPNE_SIGN_IN_'.strtoupper($key).'_';
            $providers[$key] = [
                'name' => env($named.'NAME'),
                'issuer' => env($named.'ISSUER'),
                'client_id' => env($named.'CLIENT_ID'),
                'client_secret' => env($named.'CLIENT_SECRET'),
                'owns_addresses' => env($named.'OWNS_ADDRESSES', false),
                'registers' => env($named.'REGISTERS'),
                'signs_out_stopped' => env($named.'SIGNS_OUT_STOPPED', false),
            ];
        }

        return $providers;
    })(),

    /*
    |--------------------------------------------------------------------------
    | Outbound HTTP
    |--------------------------------------------------------------------------
    |
    | Tuning for App\Outbound\SafeHttpFetcher, the single seam through which this
    | app fetches a member-supplied URL. These are limits, not a feature switch:
    | whether anything fetches at all is an admin setting, and nothing here can
    | relax the SSRF guard.
    |
    | The three deadlines nest. A single request may take 'request_timeout'; one
    | fetch (a request plus its redirects) may take 'fetch_timeout'; a whole job
    | (page + oEmbed + image) budgets 'job_timeout'. Without the outer two, a
    | chain of individually-legal slow hops adds up to an unbounded job
    | (docs/internals/outbound-http.md, "Size and time limits").
    |
    | 'denied_cidrs' only ever adds to the built-in non-global list — an operator
    | can exclude, say, an internal range that resolves publicly, but cannot
    | re-permit anything the guard rejects.
    |
    | There is deliberately no proxy setting. An HTTP/SOCKS proxy resolves the
    | destination host itself, which bypasses the address the guard validated and
    | pinned; supporting one means making the proxy the enforcement point, which
    | is a different contract than a config value. The fetcher also disables the
    | proxy environment variables libcurl would otherwise honour.
    |
    */

    'outbound' => [
        'request_timeout' => (int) env('OPENPNE_OUTBOUND_REQUEST_TIMEOUT', 8),
        'connect_timeout' => (int) env('OPENPNE_OUTBOUND_CONNECT_TIMEOUT', 3),
        'fetch_timeout' => (int) env('OPENPNE_OUTBOUND_FETCH_TIMEOUT', 10),
        'job_timeout' => (int) env('OPENPNE_OUTBOUND_JOB_TIMEOUT', 20),
        'max_redirects' => (int) env('OPENPNE_OUTBOUND_MAX_REDIRECTS', 3),
        // Read caps, applied to the DECODED byte count: a Content-Length check alone
        // lets a small gzip response expand without bound.
        'max_html_bytes' => (int) env('OPENPNE_OUTBOUND_MAX_HTML_BYTES', 512 * 1024),
        'max_image_bytes' => (int) env('OPENPNE_OUTBOUND_MAX_IMAGE_BYTES', 5 * 1024 * 1024),
        // Total pixels a fetched image may decode to, which is what bounds memory: the per-side limit
        // alone permits 5000 x 5000, some 200 MB under GD (docs/internals/security.md, "Decoding an upload").
        'max_image_pixels' => (int) env('OPENPNE_OUTBOUND_MAX_IMAGE_PIXELS', 4_000_000),
        'denied_cidrs' => array_filter(explode(',', (string) env('OPENPNE_OUTBOUND_DENIED_CIDRS', ''))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Live updates
    |--------------------------------------------------------------------------
    |
    | An open conversation is told at once of something new by a process that runs
    | beside the site (bin/live-hub.php). 'url' is where PHP reaches that process,
    | and 'secret' is what the two share, of at least 32 characters. Without both,
    | the page asks at an interval (docs/internals/live-updates.md).
    |
    */

    'live' => [
        'url' => rtrim((string) env('OPENPNE_LIVE_URL', ''), '/'),
        'secret' => (string) env('OPENPNE_LIVE_SECRET', ''),
    ],

];
