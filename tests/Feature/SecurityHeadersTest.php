<?php

use Illuminate\Support\Facades\Vite;

beforeEach(function () {
    $this->withoutVite();
});

it('sends a nonce-based content security policy matching the inline script', function () {
    $response = $this->get(route('login'))->assertOk();

    $nonce = Vite::cspNonce();
    expect($nonce)->not->toBeEmpty();

    $response
        ->assertHeader('Content-Security-Policy', "default-src 'self'; script-src 'self' 'nonce-{$nonce}'; style-src 'self' 'nonce-{$nonce}'; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'")
        ->assertSee('<script nonce="'.$nonce.'">', false);
});

it('sends the isolation and permissions headers', function () {
    $this->get(route('login'))
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
        ->assertHeader('Cross-Origin-Embedder-Policy', 'require-corp')
        ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()')
        ->assertHeader('X-Frame-Options', 'DENY');
});

it('sends the headers on pages outside the web routes', function () {
    $this->get('/no-such-page')
        ->assertNotFound()
        ->assertHeader('Content-Security-Policy')
        ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
});

it('sends redirects without a body', function () {
    $this->get(route('home'))
        ->assertRedirect(route('login'))
        ->assertContent('');
});

it('keeps the content security policy when the Telescope path is empty', function (bool $isEnabled, ?string $domain) {
    config()->set(['telescope.enabled' => $isEnabled, 'telescope.path' => '', 'telescope.domain' => $domain]);

    $this->get(route('login'))->assertOk()->assertHeader('Content-Security-Policy');
})->with([
    'Telescope off' => [false, null],
    'Telescope on' => [true, null],
    'Telescope on its own domain' => [true, 'telescope.example.test'],
]);

it('leaves out the content security policy on Telescope pages only', function (string $path, ?string $domain, string $url, bool $hasPolicy) {
    config()->set(['telescope.enabled' => true, 'telescope.path' => $path, 'telescope.domain' => $domain]);

    expect($this->get($url)->headers->has('Content-Security-Policy'))->toBe($hasPolicy);
})->with([
    'index' => ['telescope', null, 'http://localhost/telescope', false],
    'nested page' => ['telescope', null, 'http://localhost/telescope/requests', false],
    'path with the same prefix' => ['telescope', null, 'http://localhost/telescopes', true],
    'own domain' => ['', 'telescope.example.test', 'http://telescope.example.test/requests', false],
    'same path on another domain' => ['telescope', 'telescope.example.test', 'http://localhost/telescope', true],
]);

it('sends the content security policy on the Telescope path while Telescope is off', function () {
    config()->set('telescope.enabled', false);

    $this->get('/telescope')->assertNotFound()->assertHeader('Content-Security-Policy');
});
