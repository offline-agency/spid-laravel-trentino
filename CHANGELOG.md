# Changelog

All notable changes to `offline-agency/spid-laravel-trentino` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). From 2.0.0 on, every GitHub Release also carries automatically generated notes.

## [Unreleased]

### Added
- AAC claims are read both with and without the `enti-` prefix (`enti-codicefiscale` or `codicefiscale`, and likewise `spid`, `acr`, `issuersource`). The getters and the `toArray()` keys are unchanged.
- Local AAC simulator for development (`local_simulator` configuration, `SPID_TRENTINO_LOCAL_SIMULATOR`): when enabled and the environment is in `local_simulator.environments` (default `local`, never `production`), the OIDC client is replaced by `LocalSimulator\LocalAacClient` and `GET`/`POST /spid/local-aac/authorize` (`spid.local-aac.authorize`, `spid.local-aac.respond`) serve a standalone, publishable page (`spid-laravel-trentino::local-aac`) to log in as an existing user or a new synthetic identity, or to deny consent. State checked with `hash_equals`, one-time codes bound to the state and valid for 300 seconds, fiscal codes sent as 16 characters without the `TINIT-` prefix. New `SessionKeys::LOCAL_SIMULATOR_STATE`. See [docs/local-simulator.md](docs/local-simulator.md).
- Transaction log for the SPID/CIE OIDC retention policy (based on #3): every OIDC message of a login (authentication, token, userinfo, refresh, logout) is stored encrypted with an HMAC-SHA256, grouped by transaction id; `spid:prune-logs` command with a 24-month floor; `transaction_log` configuration; `SessionKeys::TRANSACTION_ID`. Access and refresh tokens are stored only as SHA-256 hashes and the client secret never.
- `transaction_log.fail_closed` option (default `false`): aborts a login or token refresh whose transaction log row cannot be written, with the message `SPID login is temporarily unavailable. Please try again later.`; logout is never blocked. New `TransactionLogUnavailable` exception (KI-17).
- `spid:check-logs` health check (`--max-age`, `--sample`): fails when the log is disabled, its table is missing, a recent write failed with no row written since, a recent successful login produced no row, or a sampled row does not verify. The times of the last successful login and of the last failed write are kept in the cache (`SpidTrentino::LAST_LOGIN_CACHE_KEY`, `SpidTransactionLogger::LAST_WRITE_FAILURE_CACHE_KEY`) (KI-17).
- Tamper-evident transaction log: versioned HMAC keys (`transaction_log.keys`, `transaction_log.current_key`, recorded per row in `key_id`), a SHA-256 hash chain linking every row to the previous one, prune checkpoints, `spid:verify-logs` to check HMACs and links, and `spid:log-digest` to write daily chain digests to write-once storage (`transaction_log.digest_disk`, off by default). New publishable migration `spid_transaction_logs_add_tamper_evidence`; see [UPGRADE.md](UPGRADE.md). Requires `illuminate/filesystem`.

### Changed
- `spid:prune-logs` deletes only the oldest contiguous run of expired rows and records a checkpoint, so the remaining chain has no gaps.

### Fixed
- Rotating `APP_KEY` no longer makes older transaction log rows fail `verifyIntegrity()`: rows signed with `APP_KEY` are also verified with `APP_PREVIOUS_KEYS`, and dedicated HMAC keys can be configured (KI-13). The log is now tamper-evident (KI-15).
- `required_acr` and `allowed_issuer_sources` options (off by default): the minimum SPID level is requested with `acr_values` and enforced on the callback (verified ID token `acr`, then `enti-acr.acr`; higher levels accepted, unknown levels rejected), and logins from identity providers outside the list are refused. Claim locations are configurable with `claims.acr` and `claims.issuer_source`. Rejected logins get a dedicated message, the `AuthenticationRejected` exception and an `authentication_rejected` transaction log row (KI-18).
- `throttle` option (default `'20,1'`): the `spid.login` and `spid.callback` routes are rate limited per client IP and route through the `spid-laravel-trentino` rate limiter, so unauthenticated requests cannot grow the transaction log without bound (KI-16). Set it to `null` to disable the limit; see [UPGRADE.md](UPGRADE.md).
- `spid:normalize-fiscal-codes {--dry-run}` to normalize the fiscal codes of existing users, refusing to create duplicates (KI-19).
- `Support\FiscalCode::normalize()` and `MockOpenIDConnectClient::NORMALIZED_FISCAL_CODE`.

### Changed
- **Breaking:** fiscal codes are normalized (trimmed, uppercase, without the `TINIT-` prefix) before local users are matched and stored; `SpidTrentinoUser::getFiscalNumber()` returns the normalized value and `LogRedactor` hashes it. Run `spid:normalize-fiscal-codes` while the application is in maintenance mode, right after deploying and before the first login; see [UPGRADE.md](UPGRADE.md) (KI-19).

### Changed
- Requires `illuminate/validation` (`^12.69|^13.30`), used by the local simulator. Laravel applications already have it.

## [2.1.0] - 2026-10-07

### Added
- `session_fallback` option (off by default): recovers a login whose callback arrives without the session cookie, using a single-use cache entry keyed by state and bound to the client IP address and user agent. Based on the cache fallback proposed in #2.

## [2.0.0] - 2026-10-07

See [UPGRADE.md](UPGRADE.md) for the breaking changes.

### Added
- `LaravelOpenIDConnectClient`: jumbojett 1.x adapted to Laravel (Laravel session instead of the native session, redirects returned as responses instead of `exit`, Laravel HTTP client).
- Discovery document and JWKS caching (`cache_ttl`), with one forced JWKS refresh when AAC rotates its signing key.
- `SessionKeys` constants for every session key and `SessionExpiry` to read and compare the token expiry.
- `TokenResponse` to normalize token endpoint responses, and `LogRedactor` for pseudonymized log context.
- Publishable migration (`spid-laravel-trentino-migrations`) and views (`spid-laravel-trentino-views`).
- Automatic registration of the `spid.valid` and `spid.refresh` middleware aliases.
- `register_routes`, `logout_redirect_to` and `error_redirect_to` configuration keys.
- `email` claim in `SpidTrentinoUser`.
- CI matrix (PHP 8.4/8.5 x Laravel 12/13, lowest and stable), 100% coverage gate, PHPStan level max, Pint, automatic releases from Conventional Commit PR titles, Dependabot, issue and PR templates, `publiccode.yml`.

### Changed
- Requires PHP 8.4+ and Laravel 12.69+ or 13.30+; depends on `illuminate/*` components instead of `laravel/framework`.
- `jumbojett/openid-connect-php` 1.x.
- Configuration file renamed to `config/spid-laravel-trentino.php`, published with the `spid-laravel-trentino-config` tag.
- Default logout route moved to `POST /spid/logout`.
- Session keys renamed and prefixed with `spid_trentino_`; the expiry is stored as an ISO-8601 string.
- `SpidTrentino` is bound per request and receives the OIDC client by injection; `redirectToLogin()` returns a `RedirectResponse` and `handleCallback()` returns the `SpidTrentinoUser`.
- Login failures redirect to `error_redirect_to` with a flash message instead of throwing.
- Events expose a readonly `$user`.

### Removed
- `laravel/framework` and `firebase/php-jwt` requirements.
- `SpidAuthenticatesUsers::spidLogout()` (use `SpidTrentino::logout()`).
- The `spid-laravel-trentino.auth` container binding.
- The unused `AacLoginButton.vue` component and the StyleCI configuration.

### Fixed
- `spid.valid` read the SPID user from the wrong session key and logged every user out.
- `redirect_to` was read from the wrong config key and never applied; the config publish tag did not match the documentation.
- The facade resolved a binding that did not exist.
- Token expiry was never stored and the ID token was never validated, because the token response is an object, not an array; tokens were written to the session twice.
- `logout()` read a private property and failed; the controller logout did not dispatch `SpidTrentinoLoggedOut`.
- Callback failures were rethrown to the user.
- Token refresh read the wrong session keys, and a failed refresh left the user logged in without tokens.
- `MockOpenIDConnectClient` used claim names that do not match AAC and was incompatible with jumbojett 1.x.
- Events used `SerializesModels` on a plain DTO.
- Users could not be persisted without a migration; the default `users` table rejected users without email and password.
- The Blade login button linked to a fallback `/aac/login` and had a stray quote in its class attribute.
- The default `POST /logout` route collided with Breeze, Jetstream and Fortify.

### Security
- Tokens, the client secret and personal data are no longer written to logs.
- ID tokens without `exp`, or whose `aud` does not contain the client id, are rejected.
- A userinfo response without a fiscal code can no longer log the browser into an unrelated account.
- An email returned by SPID never takes over another local account.

### Documentation
- Developer documentation under `docs/`: installation, configuration, user model, authentication flow, session and tokens, middleware, events, user DTO, extending, troubleshooting, security, architecture, development and known issues.
- README rewritten as an entry point with a quick start, a minimal working example and links to every document.

## [1.0.0-dev] - 2025-06-17 (never tagged)

### Added
- First implementation (2025-06-08): SPID login through AAC Trentino with OpenID Connect and PKCE, session storage of user and tokens, login and logout events, `spid.valid` and `spid.refresh` middleware, configurable controller, Blade login button.

### Changed
- 2025-06-17: login handling moved from an event listener to `SpidAuthController`; README rewrite.

### Fixed
- 2025-06-17: claim mapping, configuration path, session persistence in the callback.
