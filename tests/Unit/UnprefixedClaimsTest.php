<?php

declare(strict_types=1);

use OfflineAgency\SpidLaravelTrentino\SpidTrentinoUser;
use OfflineAgency\SpidLaravelTrentino\Support\ClaimPath;

// Trentino Digitale renames the AAC claims by dropping the "enti-" prefix: both forms must work.
function aacPayload(string $prefix): array
{
    return [
        'sub' => 'abc',
        $prefix.'codicefiscale' => ['fiscalCode' => 'TINIT-RSSMRA80A01H501U'],
        $prefix.'spid' => ['spidCode' => 'SPID0000000001'],
        $prefix.'acr' => ['acr' => 'https://www.spid.gov.it/SpidL2'],
        $prefix.'issuersource' => ['issuerSource' => 'https://idp.example.com'],
    ];
}

it('reads the claims with and without the enti- prefix', function (string $prefix) {
    $user = SpidTrentinoUser::fromArray(aacPayload($prefix));

    expect($user->getFiscalNumber())->toBe('RSSMRA80A01H501U')
        ->and($user->getEntiSpid())->toBe(['spidCode' => 'SPID0000000001'])
        ->and($user->getEntiAcr())->toBe(['acr' => 'https://www.spid.gov.it/SpidL2'])
        ->and($user->getEntiIssuerSource())->toBe(['issuerSource' => 'https://idp.example.com']);
})->with(['enti-', '']);

it('falls back to the unprefixed claim when the prefixed one is empty', function () {
    $user = SpidTrentinoUser::fromArray(['enti-codicefiscale' => []] + aacPayload(''));

    expect($user->getFiscalNumber())->toBe('RSSMRA80A01H501U');
});

it('finds the level and the identity source in both forms with the default claim paths', function (string $prefix) {
    $sources = ['userinfo' => aacPayload($prefix), 'id_token' => []];

    expect(ClaimPath::first(config('spid-laravel-trentino.claims.acr'), $sources))->toBe('https://www.spid.gov.it/SpidL2')
        ->and(ClaimPath::first(config('spid-laravel-trentino.claims.issuer_source'), $sources))->toBe('https://idp.example.com');
})->with(['enti-', '']);
