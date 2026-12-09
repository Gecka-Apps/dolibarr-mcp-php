<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use Illuminate\Support\Facades\File;
use Tests\Feature\Admin\Concerns\InteractsWithDolibarr;

uses(InteractsWithDolibarr::class);

beforeEach(function () {
    $this->installServer();
    $this->forbidResolve();
});

it('answers in English by default', function () {
    $this->postJson('/api/auth/login', [])
        ->assertJsonValidationErrors(['api_key' => 'The api key field is required.']);
});

it('answers in the language the interface sends', function (string $header) {
    $this->withHeader('Accept-Language', $header)
        ->postJson('/api/auth/login', [])
        ->assertJsonValidationErrors(['api_key' => 'Le champ clé d’API est obligatoire.']);
})->with(['fr', 'fr-FR,fr;q=0.9,en;q=0.8']);

it('prefers the language chosen in the interface to the browser one', function () {
    $this->withCredentials()
        ->withUnencryptedCookie('locale', 'fr')
        ->withHeader('Accept-Language', 'en')
        ->postJson('/api/auth/login', [])
        ->assertJsonValidationErrors(['api_key' => 'Le champ clé d’API est obligatoire.']);
});

it('falls back to English for an unsupported language', function () {
    $this->withCredentials()
        ->withUnencryptedCookie('locale', 'de')
        ->withHeader('Accept-Language', 'de-DE,es;q=0.8')
        ->postJson('/api/auth/login', [])
        ->assertJsonValidationErrors(['api_key' => 'The api key field is required.']);
});

it('translates the messages of the server', function () {
    $this->withHeader('Accept-Language', 'fr')
        ->postJson('/api/install', [])
        ->assertConflict()
        ->assertJsonPath('message', 'Le serveur est déjà installé.');
});

it('has a French entry for every string the server translates', function () {
    $french = json_decode((string) file_get_contents(lang_path('fr.json')), true, flags: JSON_THROW_ON_ERROR);
    $files = [...File::allFiles(app_path()), ...File::allFiles(resource_path('views')), ...File::allFiles(base_path('routes'))];
    $keys = [];

    foreach ($files as $file) {
        preg_match_all("/__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $file->getContents(), $matches);
        array_push($keys, ...array_map(stripslashes(...), $matches[1]));
    }

    expect($keys)->not->toBeEmpty()
        ->and(array_values(array_diff(array_unique($keys), array_keys($french))))->toBe([]);
});

it('writes no dash as punctuation in the French strings', function () {
    $french = (string) file_get_contents(lang_path('fr.json')) . file_get_contents(lang_path('fr/validation.php'));

    expect($french)->not->toContain('—')->and($french)->not->toContain('–');
});
