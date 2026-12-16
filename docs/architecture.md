# Architecture

This page is for maintainers. It maps the classes under `src/`, how they are wired in the container, and where the OIDC library ends and the package begins.

## Component diagram

```mermaid
flowchart LR
    subgraph App["Host application"]
        R["routes/spid-trentino-auth.php<br/>spid.login, spid.callback, spid.logout"]
        MW["spid.refresh / spid.valid"]
        U["User model"]
    end

    subgraph Pkg["OfflineAgency\SpidLaravelTrentino"]
        C["Http\Controllers\SpidAuthController<br/>+ Traits\SpidAuthenticatesUsers"]
        S["SpidTrentino<br/>(scoped)"]
        O["OpenIdConnect\LaravelOpenIDConnectClient<br/>(new instance per resolve)"]
        DTO["SpidTrentinoUser"]
        EV["Events\SpidTrentinoLoggedIn / LoggedOut"]
        SUP["Support\SessionExpiry, TokenResponse, LogRedactor<br/>SessionKeys"]
        RF["Http\Middleware\RefreshSpidTokenIfNeeded"]
        EN["Http\Middleware\EnsureValidSpidToken"]
        P["SpidTrentinoServiceProvider"]
    end

    J["Jumbojett\OpenIDConnectClient"]
    AAC[("AAC Trentino")]

    R --> C
    C --> S
    C --> U
    S --> O
    S --> DTO
    S --> EV
    S --> SUP
    O -->|extends| J
    O -->|Laravel HTTP client| AAC
    MW --> RF
    MW --> EN
    RF --> S
    RF --> SUP
    EN --> SUP
    P -.binds.-> O
    P -.binds.-> S
    P -.aliases.-> MW
```

## Class map

| Class | Responsibility | Depends on |
|-------|----------------|------------|
| `SpidTrentinoServiceProvider` | Merges config, binds the OIDC client and the service, registers middleware aliases, views, routes (unless `register_routes` is false), the local simulator routes (only while it is active) and publish tags | Config, Router, URL |
| `SpidTrentino` | Service used by controller, middleware and facade: login redirect, callback, token refresh, logout, userinfo | `LaravelOpenIDConnectClient`, `TokenResponse`, `SessionExpiry`, `LogRedactor`, events, Auth, Session, Request, Log, Event facades |
| `SpidTrentinoFacade` | Facade with accessor `SpidTrentino::class` (alias `SpidTrentino`) | `SpidTrentino` |
| `OpenIdConnect\LaravelOpenIDConnectClient` | jumbojett adapted to Laravel (session, redirects, HTTP, caching, claim hardening, token response guard) | `Jumbojett\OpenIDConnectClient`, Session, Cache, Http, Request facades |
| `SpidTrentinoUser` | DTO of the userinfo claims, tolerant hydration, `toArray()` | none |
| `SessionKeys` | Constants for every session key | none |
| `Support\SessionExpiry` | Reads, writes and compares the access-token expiry | Session, Carbon |
| `Support\TokenResponse` | Normalizes token endpoint responses (object or array) | Carbon |
| `Support\LogRedactor` | Keyed hashes for log context | Config (`app.key`) |
| `Services\SpidTransactionLogger` | Writes the SPID/CIE OIDC transaction log; redacts tokens; never throws | `Models\SpidTransactionLog`, Config, Request, Log, Str |
| `Models\SpidTransactionLog` | Eloquent model of the transaction log: encrypted payload, HMAC integrity with the row's key, appends through the hash chain, `forTransaction` and `expired` scopes | Eloquent, Config, `Support\TransactionLogKeys`, `Support\TransactionLogChain` |
| `Support\TransactionLogKeys` | Resolves the versioned HMAC keys (`app` is `APP_KEY`) | Config |
| `Support\TransactionLogChain` | Genesis and link hashes; appends a row under the lock of the chain head | Database, Carbon |
| `Support\TransactionLogVerifier`, `Support\VerificationResult` | Checks HMAC, links and chain head over an id range, anchored on the preceding row or the last prune checkpoint | `Models\SpidTransactionLog` |
| `Console\Commands\PruneSpidTransactionLogs` | `spid:prune-logs` (24-month floor, `--dry-run`, `--months`); deletes the contiguous expired prefix and records a checkpoint | `Models\SpidTransactionLog`, Config |
| `Console\Commands\VerifySpidTransactionLogs` | `spid:verify-logs` (`--from`, `--to`) | `Support\TransactionLogVerifier` |
| `Console\Commands\WriteSpidTransactionLogDigest` | `spid:log-digest` (`--date`): daily chain digest on `transaction_log.digest_disk` | `Models\SpidTransactionLog`, Config, Storage |
| `Http\Controllers\SpidAuthController` | `login`, `callback`, `logout` actions | `SpidTrentino`, `SpidAuthenticatesUsers` |
| `Traits\SpidAuthenticatesUsers` | `authenticateFromSpid()`, `spidLoginFailed()`, `redirectTo()` | Eloquent, Auth, Session, Redirect, Config, Log |
| `Http\Middleware\RefreshSpidTokenIfNeeded` | Refresh within 60 s of expiry, forget tokens on failure | `SpidTrentino`, `SessionExpiry` |
| `Http\Middleware\EnsureValidSpidToken` | End the session when the SPID user or token is missing or expired | `SessionExpiry`, Auth, Session, Redirect, Response, URL |
| `Events\SpidTrentinoLoggedIn`, `Events\SpidTrentinoLoggedOut` | Carry the `SpidTrentinoUser` | `SpidTrentinoUser` |
| `Testing\MockOpenIDConnectClient` | Offline client for application tests | `LaravelOpenIDConnectClient` |
| `LocalSimulator\LocalAacClient` | Client used by the [local simulator](local-simulator.md): state in the session, one-time codes in the cache | `MockOpenIDConnectClient`, Session, Cache, URL |
| `Http\Controllers\LocalAacController` | Simulator page (`show`) and grant/deny form (`respond`) | `LocalAacClient`, Validator, Config, Redirect, URL, view factory |

## Container bindings

| Abstract | Binding | Why |
|----------|---------|-----|
| `LaravelOpenIDConnectClient::class` | `bind` (new instance per resolution), built from config in `makeClient()`, or a `LocalAacClient` while the [local simulator](local-simulator.md) is active | The client holds per-flow state (tokens, discovery); never share it |
| `SpidTrentino::class` | `scoped` (one per request or job) | Safe under Octane and queue workers; the facade and the middleware get the same instance within a request |

`SpidTrentino` receives the client through constructor injection, and the controller and middleware receive `SpidTrentino` the same way. Nothing is created with `new`, so tests and applications can swap the client:

```php
use OfflineAgency\SpidLaravelTrentino\OpenIdConnect\LaravelOpenIDConnectClient;
use OfflineAgency\SpidLaravelTrentino\Testing\MockOpenIDConnectClient;

app()->instance(LaravelOpenIDConnectClient::class, new MockOpenIDConnectClient);
app()->forgetScopedInstances(); // only if SpidTrentino was already resolved in this request
```

## What jumbojett does, what the subclass changes

`Jumbojett\OpenIDConnectClient` (1.x) still implements the protocol: discovery, authorization request (state, nonce, PKCE), token request, ID token signature and claim verification, userinfo, refresh.

`LaravelOpenIDConnectClient` overrides:

| Method | Change |
|--------|--------|
| `authenticate()` | Passes the current request's `code`, `state`, `error`, `error_description` to `authenticateWith()` |
| `authenticateWith(array $parameters)` | New: swaps `$_REQUEST` with the whitelisted string parameters for the parent call, restores it in `finally`, clears the code verifier on success |
| `authorizationRedirect()` | New: returns the authorization redirect as a `RedirectResponse` |
| `redirect()` | Throws `HttpResponseException` instead of `header()` plus `exit` |
| `startSession()`, `commitSession()` | No-ops (the Laravel session is managed by `StartSession`) |
| `getSessionKey()`, `setSessionKey()`, `unsetSessionKey()` | Laravel session with `SessionKeys::OIDC_PREFIX` |
| `fetchURL()` | Laravel HTTP client; caches unauthenticated JSON GETs for `cache_ttl`; turns non-200 or non-JSON metadata and connection errors into `OpenIDConnectClientException` |
| `verifyJWTSignature()` | When jumbojett throws (for example an unknown `kid`), drops a cached JWKS once and retries; a plain `false` is not retried ([KI-06](known-issues.md#ki-06-key-rotation-that-keeps-the-same-key-id-is-not-retried)) |
| `verifyJWTClaims()` | Requires string `iss` and `sub`, the client id in `aud`, integer `exp` (ID tokens) before the parent checks |
| `requestTokens()` | Rejects token responses that are not objects or lack string `access_token` and `id_token` |
| `getResponseContentType()` | Returns the content type captured by the Laravel HTTP client |

## Design rules

- **No `Illuminate\Foundation` in `src/`.** The package requires `illuminate/*` components, not `laravel/framework`, so `src/` uses facades and contracts instead of helpers such as `config()`, `redirect()` or `now()`. An architecture test enforces it (`tests/Arch/ArchTest.php`).
- **No native session.** `src/` never reads `$_SESSION` (also enforced by an architecture test). `$_REQUEST` is touched only inside `authenticateWith()`.
- **Strict types** in every source file; PHPStan at level max without a baseline.
- **Exceptions:** protocol and provider failures surface as `Jumbojett\OpenIDConnectClientException`, which the controller turns into the error redirect. Configuration mistakes (`LogicException`, `InvalidArgumentException`) are left to surface as 500s.
