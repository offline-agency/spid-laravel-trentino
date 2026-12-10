# Local AAC simulator

The local simulator lets you try the whole SPID login on your machine without AAC Trentino or any real identity provider. `/spid/login` sends the browser to a page served by the package, where you pick a synthetic identity, grant or deny consent; the browser then comes back to `/spid/callback` and the normal package flow runs (state check, tokens, userinfo, user creation or update by fiscal code, login, redirect).

It is meant for development only. For automated tests keep using [`MockOpenIDConnectClient`](development.md#mockopenidconnectclient).

## Enable it

```dotenv
APP_ENV=local
SPID_TRENTINO_LOCAL_SIMULATOR=true
```

Both conditions are required:

1. `local_simulator.enabled` is true (`SPID_TRENTINO_LOCAL_SIMULATOR`, read with `FILTER_VALIDATE_BOOL`, so `true`, `1`, `on`, `yes` enable it);
2. the application environment is in `local_simulator.environments` (default `['local']`; wildcards such as `dev-*` work, as in `App::environment()`).

The simulator is **never** active when the environment is `production`, even if the flag is set and the list contains `production`.

When it is active:

- `LaravelOpenIDConnectClient` resolves to `LocalSimulator\LocalAacClient` instead of the AAC client (no HTTP calls, no client credentials needed);
- the routes `GET` and `POST` `local_simulator.path` (default `/spid/local-aac/authorize`, names `spid.local-aac.authorize` and `spid.local-aac.respond`, `web` middleware) are registered.

When it is not active those routes do not exist (404) and nothing else changes.

The decision is taken when the application boots, so after changing the flag clear the cached configuration (`php artisan config:clear`).

## Configuration

| Key | Default | Env var | Effect |
|-----|---------|---------|--------|
| `local_simulator.enabled` | `false` | `SPID_TRENTINO_LOCAL_SIMULATOR` | Turns the simulator on (see the conditions above). |
| `local_simulator.environments` | `['local']` | none | Environments where the simulator may run. `production` is always excluded. |
| `local_simulator.path` | `/spid/local-aac/authorize` | none | Path of the simulator page (GET) and of its form (POST). |

## The simulator page

The page is a standalone HTML document (it does not use your layout) with a "Simulatore locale SPID" banner. It offers:

- **Utenti esistenti**: up to 50 users of the configured user model (`auth.providers.users.model`) that have a `fiscal_code`, ordered by `surname` and `name`. "Accedi come" logs in as that user. If the model has a `roles` relation, the role names are shown next to each user; otherwise nothing is shown.
- **Nuova identità**: fiscal code, name, surname and email of a new synthetic identity (prefilled with fictitious data). The fiscal code must be 16 letters or digits; it is sent upper-case and **without** the `TINIT-` prefix, so it fits a `varchar(16)` column.
- **Nega il consenso**: returns `error=access_denied` to the callback, as AAC does when the user cancels; the package then redirects to `error_redirect_to` with the usual error message.

To restyle it, publish the views and edit `resources/views/vendor/spid-laravel-trentino/local-aac.blade.php`:

```bash
php artisan vendor:publish --tag=spid-laravel-trentino-views
```

## How it works

1. `GET /spid/login`: `LocalAacClient::authorizationRedirect()` stores a random 40-character state in the session (`SessionKeys::LOCAL_SIMULATOR_STATE`) and redirects to the simulator page with that state.
2. On "grant" the simulator stores AAC-shaped claims (`sub`, `given_name`, `family_name`, `email`, `preferred_username`, `enti-codicefiscale`, `enti-spid`, `enti-acr`, `enti-issuersource`) in the cache under a random one-time code, bound to the state, for 300 seconds, and redirects to `spid.callback` with `code` and `state`. On "deny" it redirects with `error=access_denied`, `error_description` and `state`.
3. `GET /spid/callback`: `LocalAacClient::authenticateWith()` consumes the session state and compares it with `hash_equals()` (a forged or missing state fails with `Unable to determine state`), reports `error`/`error_description`, then pulls the code from the cache (an unknown, expired, reused or other-login code fails). The claims become the userinfo response and the rest of the callback is the regular package flow, transaction log included.

The tokens in the session are the fixed values of `MockOpenIDConnectClient` (`mock-access-token`, ...): `spid.refresh` and `spid.valid` work as usual.

## Security notes

- The simulator lets anyone who reaches it log in as any user with a fiscal code. That is why it requires both the flag and an allowed environment and is hard-disabled in production. Do not add shared or internet-facing environments to `local_simulator.environments`.
- Use synthetic data only: the page lists real rows of your users table.
