<?php

use App\Console\Commands\IssueApiToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Runs against the real dev database like the rest of the suite, so every
 * token created here is deleted again by name.
 */
afterEach(function () {
    PersonalAccessToken::where('name', 'like', 'screen-test%')->delete();
});

it('shows the reporting token screen', function () {
    test()->actingAs(getDefaultAdmin())
        ->get(route('admin.settings.report_tokens.index'))
        ->assertOk()
        ->assertSee(trans('report_tokens.title'));
});

it('generates a token and shows the plain text exactly once', function () {
    $response = test()->actingAs(getDefaultAdmin())
        /**
         * Strings, because that is what a browser posts. An int here passed
         * while production threw: `integer` validates the value, it does not
         * cast it, so the controller received "90" and Carbon refused it.
         */
        ->post(route('admin.settings.report_tokens.store'), [
            'name' => 'screen-test-generate',
            'days' => '90',
        ])
        ->assertRedirect();

    $plain = session('plain_text_token');

    expect($plain)->not->toBeNull();

    $token = PersonalAccessToken::findToken($plain);

    expect($token)->not->toBeNull();
    expect($token->name)->toBe('screen-test-generate');

    // Scoped, not Sanctum's default `['*']`.
    expect($token->abilities)->toBe([IssueApiToken::ABILITY]);

    // And it carries the expiry the form asked for.
    expect($token->expires_at)->not->toBeNull();
    expect((int) floor(now()->diffInDays($token->expires_at, false)))->toBe(89);

    // The redirect target is where it gets shown — once.
    test()->actingAs(getDefaultAdmin())
        ->get(route('admin.settings.report_tokens.index'))
        ->assertOk()
        ->assertSee('screen-test-generate')
        ->assertSee($plain);

    // And it is gone from every request after that: the flash is spent and
    // the database only ever held the hash.
    test()->actingAs(getDefaultAdmin())
        ->get(route('admin.settings.report_tokens.index'))
        ->assertOk()
        ->assertSee('screen-test-generate')
        ->assertDontSee($plain);
});

it('issues a token that never expires when days is zero', function () {
    test()->actingAs(getDefaultAdmin())
        ->post(route('admin.settings.report_tokens.store'), [
            'name' => 'screen-test-forever',
            'days' => '0',
        ])
        ->assertRedirect();

    expect(PersonalAccessToken::findToken(session('plain_text_token'))->expires_at)->toBeNull();
});

it('revokes a token from the screen', function () {
    $token = getDefaultAdmin()->createToken('screen-test-revoke', [IssueApiToken::ABILITY]);

    test()->actingAs(getDefaultAdmin())
        ->delete(route('admin.settings.report_tokens.destroy', $token->accessToken->id))
        ->assertRedirect();

    expect(PersonalAccessToken::find($token->accessToken->id))->toBeNull();
});

/**
 * The list shows wildcard tokens on purpose — they predate abilities and are
 * the ones most worth rotating — so revoking has to accept the same set it
 * shows. Listing a token you cannot delete is a dead button.
 */
it('revokes a legacy wildcard token', function () {
    $token = getDefaultAdmin()->createToken('screen-test-legacy', ['*']);

    test()->actingAs(getDefaultAdmin())
        ->get(route('admin.settings.report_tokens.index'))
        ->assertOk()
        ->assertSee('screen-test-legacy');

    test()->actingAs(getDefaultAdmin())
        ->delete(route('admin.settings.report_tokens.destroy', $token->accessToken->id))
        ->assertRedirect();

    expect(PersonalAccessToken::find($token->accessToken->id))->toBeNull();
});

/**
 * The screen must not become a way to revoke tokens belonging to other parts
 * of the app just by guessing an id.
 */
it('refuses to revoke a token that is not a reporting token', function () {
    $token = getDefaultAdmin()->createToken('screen-test-foreign', ['something:else']);

    test()->actingAs(getDefaultAdmin())
        ->delete(route('admin.settings.report_tokens.destroy', $token->accessToken->id))
        ->assertNotFound();

    expect(PersonalAccessToken::find($token->accessToken->id))->not->toBeNull();
});

it('rejects the screen for a guest', function () {
    test()->get(route('admin.settings.report_tokens.index'))->assertRedirect();
});
