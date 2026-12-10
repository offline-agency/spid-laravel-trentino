<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Jumbojett\OpenIDConnectClientException;
use OfflineAgency\SpidLaravelTrentino\Http\Controllers\LocalAacController;
use OfflineAgency\SpidLaravelTrentino\LocalSimulator\LocalAacClient;
use OfflineAgency\SpidLaravelTrentino\OpenIdConnect\LaravelOpenIDConnectClient;
use OfflineAgency\SpidLaravelTrentino\SessionKeys;
use OfflineAgency\SpidLaravelTrentino\SpidTrentinoServiceProvider;
use OfflineAgency\SpidLaravelTrentino\Tests\Fixtures\Role;
use OfflineAgency\SpidLaravelTrentino\Tests\Fixtures\User;
use OfflineAgency\SpidLaravelTrentino\Tests\Fixtures\UserWithRoles;

mutates(LocalAacClient::class, LocalAacController::class, SpidTrentinoServiceProvider::class);

// Outside the "testing" environment Laravel enforces CSRF even in tests
// (PreventRequestForgery on Laravel 13, ValidateCsrfToken on Laravel 12).
beforeEach(fn () => $this->withoutMiddleware([PreventRequestForgery::class, ValidateCsrfToken::class, VerifyCsrfToken::class]));

// RefreshDatabase refuses to run unattended in production.
afterEach(fn () => app()->detectEnvironment(fn (): string => 'testing'));

/**
 * Switches the environment and the simulator flag, then boots the provider
 * again on an empty route collection, as the application would at startup.
 */
function bootLocalSimulator(mixed $enabled = true, string $environment = 'local', mixed $environments = ['local']): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config()->set('spid-laravel-trentino.local_simulator.enabled', $enabled);
    config()->set('spid-laravel-trentino.local_simulator.environments', $environments);

    $router = app('router');
    $router->setRoutes(new RouteCollection);
    (new SpidTrentinoServiceProvider(app()))->boot($router);
    $router->getRoutes()->refreshNameLookups();
    app()->forgetScopedInstances();
}

/**
 * Starts the login and returns the state the simulator page received.
 */
function startSimulatedLogin(): string
{
    $location = (string) test()->get('/spid/login')->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith(url('/spid/local-aac/authorize').'?');

    return (string) $query['state'];
}

/**
 * @return array<string, string>
 */
function callbackQuery(string $location): array
{
    expect($location)->toStartWith(url('/spid/callback').'?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    /** @var array<string, string> $query */
    return $query;
}

describe('when active', function () {
    beforeEach(fn () => bootLocalSimulator());

    it('binds the OIDC client to the simulator and registers its routes', function () {
        expect(app(LaravelOpenIDConnectClient::class))->toBeInstanceOf(LocalAacClient::class)
            ->and(route('spid.local-aac.authorize', absolute: false))->toBe('/spid/local-aac/authorize')
            ->and(Route::getRoutes()->getByName('spid.local-aac.authorize')->methods())->toBe(['GET', 'HEAD'])
            ->and(Route::getRoutes()->getByName('spid.local-aac.respond')->methods())->toBe(['POST'])
            ->and(Route::has('spid.login'))->toBeTrue();
    });

    it('serves the simulator on a configurable path', function () {
        config()->set('spid-laravel-trentino.local_simulator.path', '/dev/aac');
        bootLocalSimulator();

        expect(route('spid.local-aac.respond', absolute: false))->toBe('/dev/aac');
    });

    it('accepts env strings for the flag', function (string $value) {
        bootLocalSimulator($value);

        expect(Route::has('spid.local-aac.authorize'))->toBeTrue();
    })->with(['true', '1', 'on']);

    it('redirects the login to the simulator page with a new state kept in the session', function () {
        $state = startSimulatedLogin();

        expect(strlen($state))->toBe(40)
            ->and(session(SessionKeys::LOCAL_SIMULATOR_STATE))->toBe($state);
    });

    it('shows a standalone page with the banner, the existing users and the forms', function () {
        User::query()->forceCreate(['name' => 'Anna', 'surname' => 'Bianchi', 'email' => 'anna@example.test', 'fiscal_code' => 'BNCNNA90A41L378X']);
        User::query()->forceCreate(['name' => 'Senza', 'email' => 'senza@example.test']);
        $state = startSimulatedLogin();

        $this->get('/spid/local-aac/authorize?state='.$state)
            ->assertOk()
            ->assertSee('<!DOCTYPE html>', false)
            ->assertSee('Simulatore locale SPID')
            ->assertSee('Anna Bianchi')
            ->assertSee('BNCNNA90A41L378X')
            ->assertDontSee('Senza')
            ->assertDontSee('nessun ruolo')
            ->assertSee('value="'.$state.'"', false)
            ->assertSee('Nuova identità')
            ->assertSee('Nega il consenso');
    });

    it('says when no user has a fiscal code', function () {
        $this->get('/spid/local-aac/authorize?state=abc')
            ->assertOk()
            ->assertSee('Nessun utente con codice fiscale nel database.');
    });

    it('lists at most 50 users, ordered by surname and name', function () {
        foreach (range(1, 55) as $i) {
            User::query()->forceCreate([
                'name' => 'Nome'.$i,
                'surname' => sprintf('Cognome%02d', $i),
                'email' => "u{$i}@example.test",
                'fiscal_code' => sprintf('TSTUSR80A01H%03dZ', $i),
            ]);
        }

        $users = $this->get('/spid/local-aac/authorize?state=abc')->assertOk()->viewData('users');

        expect($users)->toHaveCount(LocalAacController::USERS_LIMIT)
            ->and($users[0]['surname'])->toBe('Cognome01')
            ->and($users[49]['surname'])->toBe('Cognome50')
            ->and($users[0]['roles'])->toBeNull();
    });

    it('shows role names when the user model has a roles relation', function () {
        Schema::create('test_roles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('name');
        });
        config()->set('auth.providers.users.model', UserWithRoles::class);
        $admin = UserWithRoles::query()->forceCreate(['name' => 'Ada', 'surname' => 'Admin', 'email' => 'ada@example.test', 'fiscal_code' => 'DMNDAA80A41H501Z']);
        UserWithRoles::query()->forceCreate(['name' => 'Bea', 'surname' => 'Base', 'email' => 'bea@example.test', 'fiscal_code' => 'BSEBEA80A41H501Z']);
        Role::query()->create(['user_id' => $admin->getKey(), 'name' => 'admin']);
        Role::query()->create(['user_id' => $admin->getKey(), 'name' => 'editor']);

        $response = $this->get('/spid/local-aac/authorize?state=abc')->assertOk();

        expect(collect($response->viewData('users'))->pluck('roles', 'name')->all())->toBe(['Ada' => 'admin, editor', 'Bea' => '']);
        $response->assertSee('admin, editor')->assertSee('nessun ruolo');
    });

    it('fails when the user model is not an Eloquent model', function () {
        config()->set('auth.providers.users.model', stdClass::class);
        $this->withoutExceptionHandling();

        $this->get('/spid/local-aac/authorize?state=abc');
    })->throws(LogicException::class, 'must be an Eloquent model');

    it('requires a state to show the page', function (string $query) {
        $this->get('/spid/local-aac/authorize'.$query)->assertRedirect()->assertSessionHasErrors('state');
    })->with(['missing' => [''], 'too long' => ['?state='.str_repeat('a', 101)]]);

    it('logs in an existing user, matched by plain fiscal code', function () {
        $user = User::query()->forceCreate(['name' => 'Anna', 'surname' => 'Bianchi', 'email' => 'anna@example.test', 'fiscal_code' => 'BNCNNA90A41L378X']);
        $state = startSimulatedLogin();

        $location = (string) $this->post('/spid/local-aac/authorize', [
            'state' => $state, 'decision' => 'grant',
            'fiscal_code' => 'BNCNNA90A41L378X', 'name' => 'Anna', 'surname' => 'Bianchi', 'email' => 'anna@example.test',
        ])->assertRedirect()->headers->get('Location');

        $query = callbackQuery($location);
        expect($query['state'])->toBe($state)->and($query['code'])->toHaveLength(40);

        $this->get($location)->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        expect(User::query()->count())->toBe(1)
            ->and(session(SessionKeys::USER)['enti-codicefiscale']['fiscalCode'])->toBe('BNCNNA90A41L378X')
            ->and(session(SessionKeys::ACCESS_TOKEN))->toBe(LocalAacClient::ACCESS_TOKEN)
            ->and(session()->has(SessionKeys::LOCAL_SIMULATOR_STATE))->toBeFalse();
    });

    it('creates a user for a new identity, with an upper-case 16-character fiscal code', function () {
        $state = startSimulatedLogin();

        $location = (string) $this->post('/spid/local-aac/authorize', [
            'state' => $state, 'decision' => 'grant',
            'fiscal_code' => 'vrdlgu85m01l378q', 'name' => 'Luigi', 'surname' => 'Verdi', 'email' => '',
        ])->headers->get('Location');

        $this->get($location)->assertRedirect('/');

        $user = User::query()->sole();
        expect($user->getAttribute('fiscal_code'))->toBe('VRDLGU85M01L378Q')
            ->and($user->getAttribute('name'))->toBe('Luigi')
            ->and($user->getAttribute('surname'))->toBe('Verdi')
            ->and($user->getAttribute('preferred_username'))->toBe('luigi.verdi')
            ->and($user->getAttribute('email'))->toBeNull();
        $this->assertAuthenticatedAs($user);
    });

    it('sends access_denied to the callback when consent is denied', function () {
        config()->set('spid-laravel-trentino.error_redirect_to', '/login-failed');
        $state = startSimulatedLogin();

        $location = (string) $this->post('/spid/local-aac/authorize', ['state' => $state, 'decision' => 'deny'])->headers->get('Location');

        expect(callbackQuery($location))->toBe([
            'error' => 'access_denied',
            'error_description' => 'The user denied consent on the local simulator',
            'state' => $state,
        ]);

        $this->get($location)
            ->assertRedirect('/login-failed')
            ->assertSessionHas(SessionKeys::ERROR, 'SPID authentication failed. Please try again.');
        $this->assertGuest();
        expect(User::query()->count())->toBe(0);
    });

    it('rejects a forged state at the callback', function () {
        $state = startSimulatedLogin();
        $location = (string) $this->post('/spid/local-aac/authorize', [
            'state' => 'forged', 'decision' => 'grant', 'fiscal_code' => 'RSSMRA80A01H501U', 'name' => 'Mario',
        ])->headers->get('Location');

        $this->get($location)->assertRedirect('/')->assertSessionHas(SessionKeys::ERROR);

        $this->assertGuest();
        expect($state)->not->toBe('forged');
    });

    it('rejects a callback without a pending login', function () {
        $location = (string) $this->post('/spid/local-aac/authorize', [
            'state' => 'abc', 'decision' => 'grant', 'fiscal_code' => 'RSSMRA80A01H501U', 'name' => 'Mario',
        ])->headers->get('Location');

        $this->get($location)->assertRedirect('/')->assertSessionHas(SessionKeys::ERROR);

        $this->assertGuest();
    });

    it('rejects an unknown code', function () {
        $state = startSimulatedLogin();

        $this->get('/spid/callback?'.http_build_query(['code' => 'unknown', 'state' => $state]))
            ->assertRedirect('/')
            ->assertSessionHas(SessionKeys::ERROR);

        $this->assertGuest();
    });

    it('accepts a code only once', function () {
        $state = startSimulatedLogin();
        $location = (string) $this->post('/spid/local-aac/authorize', [
            'state' => $state, 'decision' => 'grant', 'fiscal_code' => 'RSSMRA80A01H501U', 'name' => 'Mario',
        ])->headers->get('Location');
        $this->get($location)->assertRedirect('/');
        $this->post('/spid/logout');

        // Same code with a fresh pending login carrying the same state.
        session()->put(SessionKeys::LOCAL_SIMULATOR_STATE, $state);
        $this->get($location)->assertSessionHas(SessionKeys::ERROR);

        $this->assertGuest();
    });

    it('validates the consent form', function (array $input, string $field) {
        $this->post('/spid/local-aac/authorize', ['state' => 'abc', ...$input])->assertSessionHasErrors($field);
    })->with([
        'missing decision' => [[], 'decision'],
        'unknown decision' => [['decision' => 'maybe'], 'decision'],
        'missing fiscal code' => [['decision' => 'grant', 'name' => 'Mario'], 'fiscal_code'],
        'prefixed fiscal code' => [['decision' => 'grant', 'name' => 'Mario', 'fiscal_code' => 'TINIT-RSSMRA80A01H501U'], 'fiscal_code'],
        'short fiscal code' => [['decision' => 'grant', 'name' => 'Mario', 'fiscal_code' => 'RSSMRA80A01H501'], 'fiscal_code'],
        'missing name' => [['decision' => 'grant', 'fiscal_code' => 'RSSMRA80A01H501U'], 'name'],
        'invalid email' => [['decision' => 'grant', 'name' => 'Mario', 'fiscal_code' => 'RSSMRA80A01H501U', 'email' => 'nope'], 'email'],
        'missing state' => [['state' => null, 'decision' => 'deny'], 'state'],
    ]);
});

describe('LocalAacClient', function () {
    beforeEach(function () {
        session()->put(SessionKeys::LOCAL_SIMULATOR_STATE, 'expected-state');
    });

    it('reports the AAC error with and without a description', function (array $parameters, string $message) {
        expect(fn () => (new LocalAacClient)->authenticateWith(['state' => 'expected-state', ...$parameters]))
            ->toThrow(OpenIDConnectClientException::class, $message);
    })->with([
        'with description' => [['error' => 'access_denied', 'error_description' => 'Denied'], 'Error: access_denied Description: Denied'],
        'without description' => [['error' => 'access_denied'], 'Error: access_denied'],
    ]);

    it('rejects a missing, forged or non-string state and consumes the pending one', function (mixed $state) {
        expect(fn () => (new LocalAacClient)->authenticateWith(['state' => $state, 'code' => 'x']))
            ->toThrow(OpenIDConnectClientException::class, 'Unable to determine state')
            ->and(session()->has(SessionKeys::LOCAL_SIMULATOR_STATE))->toBeFalse();
    })->with(['missing' => null, 'forged' => 'forged', 'array' => [['expected-state']]]);

    it('rejects a code issued for another login', function () {
        $code = LocalAacClient::issueCode('another-state', LocalAacClient::claims('RSSMRA80A01H501U', 'Mario', 'Rossi', null));

        expect(fn () => (new LocalAacClient)->authenticateWith(['state' => 'expected-state', 'code' => $code]))
            ->toThrow(OpenIDConnectClientException::class, 'The authorization code is invalid or expired.');
    });

    it('rejects a malformed cache entry and a non-string code', function (mixed $entry, mixed $code) {
        Cache::put(LocalAacClient::CODE_CACHE_PREFIX.'c', $entry, 60);

        expect(fn () => (new LocalAacClient)->authenticateWith(['state' => 'expected-state', 'code' => $code]))
            ->toThrow(OpenIDConnectClientException::class, 'The authorization code is invalid or expired.');
    })->with([
        'claims missing' => [['state' => 'expected-state'], 'c'],
        'not an array' => ['claims', 'c'],
        'state missing' => [['claims' => []], 'c'],
        'code not a string' => [['state' => 'expected-state', 'claims' => []], ['c']],
    ]);

    it('exchanges a valid code for its claims, with a 300 second lifetime', function () {
        $code = LocalAacClient::issueCode('expected-state', LocalAacClient::claims('RSSMRA80A01H501U', 'Mario', 'Rossi', 'mario@example.test'));
        $client = new LocalAacClient;

        expect($client->authenticateWith(['state' => 'expected-state', 'code' => $code]))->toBeTrue()
            ->and($client->requestUserInfo('enti-codicefiscale'))->toBe(['fiscalCode' => 'RSSMRA80A01H501U', 'id' => 'local'])
            ->and($client->requestUserInfo('email'))->toBe('mario@example.test')
            ->and($client->requestUserInfo('sub'))->toBe('local-rssmra80a01h501u')
            ->and(Cache::has(LocalAacClient::CODE_CACHE_PREFIX.$code))->toBeFalse()
            ->and(LocalAacClient::CODE_TTL_SECONDS)->toBe(300);
    });

    it('builds AAC-shaped claims without the TINIT- prefix', function () {
        $claims = LocalAacClient::claims('rssmra80a01h501u', 'Mario', '', null);

        expect($claims['enti-codicefiscale']['fiscalCode'])->toBe('RSSMRA80A01H501U')
            ->and($claims['preferred_username'])->toBe('mario')
            ->and($claims['email'])->toBeNull()
            ->and($claims['enti-spid']['spidCode'])->toMatch('/^LOCAL[0-9A-F]{9}$/')
            ->and($claims['enti-acr']['acr'])->toBe('https://www.spid.gov.it/SpidL2');
    });
});

describe('when not active', function () {
    it('keeps the real client and registers no simulator route', function (mixed $enabled, string $environment, mixed $environments) {
        bootLocalSimulator($enabled, $environment, $environments);

        expect(app(LaravelOpenIDConnectClient::class))->not->toBeInstanceOf(LocalAacClient::class)
            ->and(Route::has('spid.local-aac.authorize'))->toBeFalse()
            ->and(Route::has('spid.login'))->toBeTrue();

        $this->get('/spid/local-aac/authorize?state=abc')->assertNotFound();
        $this->post('/spid/local-aac/authorize', ['state' => 'abc', 'decision' => 'deny'])->assertNotFound();
    })->with([
        'disabled (default)' => [false, 'local', ['local']],
        'flag "false"' => ['false', 'local', ['local']],
        'not a local environment' => [true, 'testing', ['local']],
        'production, even if allowed' => [true, 'production', ['local', 'production']],
        'empty allow-list' => [true, 'local', []],
        'allow-list not an array' => [true, 'local', 'local'],
    ]);

    it('is disabled by default', function () {
        expect(config('spid-laravel-trentino.local_simulator'))->toBe([
            'enabled' => false,
            'environments' => ['local'],
            'path' => '/spid/local-aac/authorize',
        ]);
    });

    it('can be allowed in another environment through the allow-list', function () {
        bootLocalSimulator(true, 'staging-dev', ['local', 'staging-*']);

        expect(Route::has('spid.local-aac.authorize'))->toBeTrue();
    });
});
