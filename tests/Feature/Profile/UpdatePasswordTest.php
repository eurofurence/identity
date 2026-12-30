<?php

use App\Models\User;
use App\Services\Auth\SessionInvalidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

test('changing the password ends the Hydra sessions of the user', function () {
    Http::fake(['*' => Http::response(null, 204)]);
    $user = User::factory()->create(['password' => Hash::make('Current-pw-1')]);
    actingAs($user);

    postJson(route('settings.update-password.store'), [
        'current_password' => 'Current-pw-1',
        'password' => 'Another-pw-2',
        'password_confirmation' => 'Another-pw-2',
    ])->assertRedirect(route('login.apps.redirect', ['app' => 'portal']));

    expect(Hash::check('Another-pw-2', $user->fresh()->password))->toBeTrue();
    // this browser is signed out as well and has to log in with the new password
    assertGuest('web');
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_contains($request->url(), '/admin/oauth2/auth/sessions/login?subject=' . $user->hashid));
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && str_contains($request->url(), '/admin/oauth2/auth/sessions/consent?subject=' . $user->hashid . '&all=true'));
});

test('a failing Hydra does not fail the password change', function () {
    Http::fake(['*' => Http::response(null, 500)]);
    $user = User::factory()->create(['password' => Hash::make('Current-pw-1')]);
    actingAs($user);

    postJson(route('settings.update-password.store'), [
        'current_password' => 'Current-pw-1',
        'password' => 'Another-pw-2',
        'password_confirmation' => 'Another-pw-2',
    ])->assertRedirect();

    expect(Hash::check('Another-pw-2', $user->fresh()->password))->toBeTrue();
});

test('browser sessions of the user are removed, an excepted one and other users are kept', function () {
    Http::fake(['*' => Http::response(null, 204)]);
    config(['session.driver' => 'database']);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $row = fn (string $id, User $owner) => ['id' => $id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()];
    DB::table('sessions')->insert([$row('current', $user), $row('elsewhere', $user), $row('someone-else', $other)]);

    (new SessionInvalidator())->invalidate($user, 'current');

    expect(DB::table('sessions')->pluck('id')->sort()->values()->all())->toBe(['current', 'someone-else']);
});

test('a pending email change does not survive a password change', function () {
    Http::fake(['*' => Http::response(null, 204)]);
    $user = User::factory()->create();
    Cache::put('user:' . $user->hashid . ':newEmail', 'new@example.org');

    (new SessionInvalidator())->invalidate($user);

    $this->get(URL::signedRoute('settings.update-profile.email.update', ['id' => $user->hashid, 'newEmail' => sha1('new@example.org')]));
    expect($user->fresh()->email)->not->toBe('new@example.org');
});

test('a TOTP secret that was shown but not confirmed does not survive a password change', function () {
    Http::fake(['*' => Http::response(null, 204)]);
    $user = User::factory()->create();
    Cache::put('user-' . $user->id . '-two-factor-user-cache', 'SECRETSECRET');

    (new SessionInvalidator())->invalidate($user);

    expect(Cache::get('user-' . $user->id . '-two-factor-user-cache'))->toBeNull();
});
