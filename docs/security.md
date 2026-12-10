# Security

This page describes what the package protects against, what it leaves to your application, and the known gaps. To report a vulnerability, see [SECURITY.md](../SECURITY.md).

## Authorization request

- **PKCE:** the client always asks for the `S256` method. jumbojett uses it when AAC lists `S256` in `code_challenge_methods_supported` of the discovery document; the code verifier is stored in the session and sent with the token request.
- **State:** a random `state` is stored in the session and compared on callback (`Unable to determine state` on mismatch). It is removed after use, so a callback cannot be replayed. The code is exchanged before the state is compared, see [KI-07](known-issues.md#ki-07-the-authorization-code-is-exchanged-before-the-state-is-checked).
- **Nonce:** a random `nonce` is sent and compared with the ID token claim when the claim is present, see [KI-02](known-issues.md#ki-02-nonce-is-optional-and-the-userinfo-subject-is-not-matched).
- **Callback parameters:** only `code`, `state`, `error` and `error_description` are read, and only when they are strings; other request input never reaches the OIDC library.

## SPID level and identity provider

By default the package accepts any SPID level and any identity provider that AAC authenticates. Services that are legally required to use a minimum level set `required_acr`:

```dotenv
SPID_TRENTINO_REQUIRED_ACR=SpidL2
SPID_TRENTINO_ALLOWED_ISSUER_SOURCES="https://idp-a.example,https://idp-b.example"   # optional
```

- The level is requested from AAC with `acr_values=https://www.spid.gov.it/SpidL2` and checked on the callback, so a login that AAC completed at a lower level is still refused.
- The level is read from the verified ID token `acr` claim first, then from the userinfo `enti-acr.acr` claim (`claims.acr`). A higher level satisfies a lower requirement. A login whose level is missing or not a SPID level is rejected.
- With `allowed_issuer_sources`, the identity provider is read from `enti-issuersource.issuerSource` (`claims.issuer_source`) and must match one of the listed values exactly; a missing value is rejected.
- The check runs before anything is stored in the session: a rejected login leaves no tokens or user behind, writes an `authentication_rejected` row to the [transaction log](transaction-log.md), logs `[SPID] Login rejected` (reason and levels, no personal data) and shows a dedicated message (see [troubleshooting](troubleshooting.md#login-rejected-for-the-spid-level-or-the-identity-provider)).
- The AAC claim names are not yet verified against a real response ([KI-01](known-issues.md#ki-01-aac-claim-names-are-not-verified-against-a-real-userinfo-response)). If AAC uses other names, change `claims.acr` and `claims.issuer_source` in the published configuration instead of disabling the check.

## Session fallback for lost cookies

Some networks (for example corporate proxies) strip the session cookie, so the callback arrives with an empty session and the login fails. Setting `session_fallback` to `true` keeps a copy of the pending login in the cache:

- what is cached: the state, nonce and PKCE verifier of the login, under a key derived from the SHA-256 of the `state`, in the default cache store;
- how long: ten minutes from the login redirect;
- who can use it: only a callback from the **same client IP address and user agent** that started the login (a SHA-256 of both is stored with the entry and compared);
- how often: once; the entry is deleted when its callback has been processed, successfully or not;
- when: only when the session does not hold the value; an intact session is always used first. Each recovered value logs `[SPID] Session fallback used`.

Trade-off: with the fallback, the browser session no longer has to match the login. Anyone who obtains the callback URL (`code` and `state`) within ten minutes, **from the same IP address and user agent**, can complete that login. Behind a shared egress IP (the same corporate proxy that motivates the option), the user agent is the only distinguishing factor. Enable it only when lost cookies are a real problem for your users, keep HTTPS everywhere, and prefer fixing the proxy or the cookie settings (see [troubleshooting](troubleshooting.md#login-fails-after-returning-from-aac-session-lost-second-tab-reloaded-callback)).

## ID token validation

Validation happens inside jumbojett's `authenticate()`, before any session or user is touched:

| Check | Done by |
|-------|---------|
| Signature (RS*/PS* with keys from the discovered `jwks_uri`, HS* with the client secret) | jumbojett |
| `iss` equals `provider_url` or the discovery `issuer` | jumbojett |
| `aud` contains the client id | jumbojett, plus a pre-check by the package that avoids a `TypeError` on a foreign string `aud` |
| `sub` present and a string | package |
| `exp` present, an integer, not expired (300 s leeway) | package requires it; jumbojett checks expiry |
| `nbf`, `at_hash` when present | jumbojett |
| `nonce` when present | jumbojett |

The package does not validate the ID token a second time with another library. Gaps: an ID token without `nonce` is accepted, and the userinfo `sub` is not compared with the ID token `sub` ([KI-02](known-issues.md#ki-02-nonce-is-optional-and-the-userinfo-subject-is-not-matched)).

## Account matching

- Local users are matched only by fiscal code (`fiscal_code`). A userinfo response without a non-empty fiscal code fails the login, so it cannot match an account with an empty or null fiscal code.
- The SPID email is copied only when no other user owns it. The package never links or takes over an existing account by email.

## Session

- **Fixation:** at login `Auth::login()` migrates the session id and `authenticateFromSpid()` regenerates it again.
- **Logout:** `SpidTrentino::logout()` and `spid.valid` invalidate the session and regenerate the CSRF token.
- **Open redirects:** post-login and post-logout targets come from configuration (`redirect_to`, `logout_redirect_to`, `error_redirect_to`) or from the intended URL stored server side by Laravel; no target is read from request parameters.
- The logout ends the application session only; the SPID session at the identity provider stays active.

## Rate limiting

Every request to `spid.login` and `spid.callback` writes a [transaction log](transaction-log.md) row that must be kept for at least 24 months, and neither route needs authentication. The package therefore limits both routes with the `spid-laravel-trentino` rate limiter: by default 20 requests per minute for each client IP on each route (`throttle` = `'20,1'`). A user needs one request on each route per login, so an IP address can complete 20 logins per minute. Throttled requests get a `429 Too Many Requests` response and write no log row. Logout is not limited.

- The limit is keyed by `Request::ip()`. Behind a load balancer or reverse proxy, configure [trusted proxies](https://laravel.com/docs/requests#configuring-trusted-proxies); otherwise every user shares the proxy's address and the limit applies to all of them together.
- Offices where many users share one public address (municipal networks behind NAT) may need a higher limit, for example `SPID_TRENTINO_THROTTLE="60,1"`.
- The limiter uses the default cache store; with several servers, use a shared store so the limit is global.
- If you register your own routes (`register_routes` = `false`), add the limiter yourself with `->middleware(ThrottleRequests::using('spid-laravel-trentino'))`.

## Transaction log

The SPID/CIE OIDC transaction log stores the OIDC messages of every login for at least 24 months, encrypted with `APP_KEY`, signed with a versioned HMAC key and linked by a SHA-256 hash chain that `spid:verify-logs` checks; access and refresh tokens only as SHA-256 hashes, the client secret never. Its searchable columns (`sub`, authorization code, IP address, user agent) are stored in clear for indexing: restrict access to the tables. The chain shows deleted, inserted and edited rows; only the daily digests on write-once storage (`transaction_log.digest_disk`) make a rebuilt chain detectable, so enable them in production. See [transaction log](transaction-log.md).

## Logging and personal data

- Tokens (access, refresh, ID), the client secret and personal data (fiscal code, names, email) are never logged by the package.
- Users are identified in log context through `OfflineAgency\SpidLaravelTrentino\Support\LogRedactor`: an HMAC-SHA256 of the value keyed with `app.key`, truncated to 16 hex characters. Fiscal codes have little entropy, so an unkeyed hash would be reversible; the keyed hash is not, as long as `APP_KEY` stays secret.
- `[SPID] Callback diagnostic` logs only booleans and the keyed hash of the session id.
- `[SPID] Authentication failed` logs the exception. Exception messages from the package and jumbojett contain no tokens. Stack traces may contain function arguments (for example the authorization code) when `zend.exception_ignore_args` is `Off`; PHP production defaults set it to `On`.
- Use `LogRedactor::user($spidUser)` in your own listeners instead of logging the DTO.

## HTTP and caching

- All calls to AAC go through the Laravel HTTP client with TLS verification on (Laravel's default).
- Only unauthenticated GET responses that are JSON objects are cached (the discovery document and the JWKS), for `cache_ttl` seconds in the default cache store. Token requests and userinfo calls are never cached.
- Use a cache store that is not shared with untrusted applications (or set a cache prefix), since a poisoned discovery document or JWKS would redirect the trust anchor.

## Production checklist

- Serve the application over HTTPS and set `SESSION_SECURE_COOKIE=true`.
- Point `SPID_TRENTINO_PROVIDER_URL` to the production AAC (the default is the test environment).
- Keep `SPID_TRENTINO_CLIENT_SECRET`, `APP_KEY` and `SPID_TRENTINO_TRANSACTION_LOG_KEYS` out of version control, and escrow every key that protected retained transaction log rows.
- Set `SPID_TRENTINO_TRANSACTION_LOG_DIGEST_DISK` to write-once storage and schedule `spid:log-digest` and `spid:verify-logs`.
- Set `APP_DEBUG=false`; set `LOG_LEVEL` to `info` or higher.
- With several servers, use a shared session store and a shared cache store.
- Keep the server clock in sync (NTP); ID token checks allow 300 seconds of skew.
- Protect routes with `['web', 'auth', 'spid.refresh', 'spid.valid']`.
- Schedule `spid:check-logs` with an alert, and decide whether a login without a transaction log record is acceptable (`transaction_log.fail_closed`).
- Set `required_acr` (and, if required, `allowed_issuer_sources`) when your service needs a minimum SPID level.
- Keep the `throttle` limit on (configure trusted proxies so it sees real client addresses).
