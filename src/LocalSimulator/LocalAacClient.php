<?php

declare(strict_types=1);

namespace OfflineAgency\SpidLaravelTrentino\LocalSimulator;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Jumbojett\OpenIDConnectClientException;
use OfflineAgency\SpidLaravelTrentino\SessionKeys;
use OfflineAgency\SpidLaravelTrentino\Testing\MockOpenIDConnectClient;

/**
 * OIDC client for local development: instead of AAC Trentino it sends the
 * browser to the local simulator (Http\Controllers\LocalAacController), where
 * the developer picks a synthetic identity, grants or denies consent.
 *
 * The callback still runs the package flow (state check, tokens, userinfo,
 * user mapping, redirect); only the identity provider is simulated. Bound by
 * SpidTrentinoServiceProvider only when the simulator is enabled and the
 * environment allows it (never in production).
 */
class LocalAacClient extends MockOpenIDConnectClient
{
    public const string CODE_CACHE_PREFIX = 'spid-laravel-trentino:local-aac:code:';

    /** Seconds a code issued by the simulator can be exchanged. */
    public const int CODE_TTL_SECONDS = 300;

    public function authorizationRedirect(): RedirectResponse
    {
        $state = Str::random(40);
        Session::put(SessionKeys::LOCAL_SIMULATOR_STATE, $state);

        return new RedirectResponse(URL::route('spid.local-aac.authorize', ['state' => $state]));
    }

    /**
     * Checks the state, then exchanges the one-time code issued by the
     * simulator for the identity chosen there.
     *
     * @param  array<array-key, mixed>  $parameters
     *
     * @throws OpenIDConnectClientException
     */
    public function authenticateWith(array $parameters): bool
    {
        $expected = Session::pull(SessionKeys::LOCAL_SIMULATOR_STATE);
        $state = $parameters['state'] ?? null;

        if (! is_string($expected) || ! is_string($state) || ! hash_equals($expected, $state)) {
            throw new OpenIDConnectClientException('Unable to determine state');
        }

        $error = $parameters['error'] ?? null;

        if (is_string($error)) {
            $description = $parameters['error_description'] ?? null;

            throw new OpenIDConnectClientException('Error: '.$error.(is_string($description) ? ' Description: '.$description : ''));
        }

        $code = $parameters['code'] ?? null;
        $issued = is_string($code) ? Cache::pull(self::CODE_CACHE_PREFIX.$code) : null;

        if (! is_array($issued) || ! is_string($issued['state'] ?? null) || ! hash_equals($issued['state'], $state) || ! is_array($issued['claims'] ?? null)) {
            throw new OpenIDConnectClientException('The authorization code is invalid or expired.');
        }

        /** @var array<string, mixed> $claims */
        $claims = $issued['claims'];
        $this->withUserInfo($claims);

        return parent::authenticateWith($parameters);
    }

    /**
     * Stores the claims of the chosen identity for the given state and
     * returns the one-time code to send to the callback.
     *
     * @param  array<string, mixed>  $claims
     */
    public static function issueCode(string $state, array $claims): string
    {
        $code = Str::random(40);
        Cache::put(self::CODE_CACHE_PREFIX.$code, ['state' => $state, 'claims' => $claims], self::CODE_TTL_SECONDS);

        return $code;
    }

    /**
     * AAC-shaped userinfo claims for a synthetic identity. The fiscal code is
     * sent as given (16 characters, no TINIT- prefix).
     *
     * @return array<string, mixed>
     */
    public static function claims(string $fiscalCode, string $name, string $surname, ?string $email): array
    {
        $fiscalCode = strtoupper($fiscalCode);

        return [
            'sub' => 'local-'.strtolower($fiscalCode),
            'given_name' => $name,
            'family_name' => $surname,
            'email' => $email,
            'preferred_username' => strtolower(trim($name.'.'.$surname, '.')),
            'enti-codicefiscale' => ['fiscalCode' => $fiscalCode, 'id' => 'local'],
            'enti-spid' => ['isSpid' => 'true', 'spidCode' => 'LOCAL'.strtoupper(substr(hash('sha256', $fiscalCode), 0, 9)), 'id' => 'local'],
            'enti-acr' => ['acr' => 'https://www.spid.gov.it/SpidL2', 'id' => 'local'],
            'enti-issuersource' => ['issuerSource' => 'https://idp.local.invalid', 'id' => 'local'],
        ];
    }
}
