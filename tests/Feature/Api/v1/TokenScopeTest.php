<?php

use App\Enums\GroupTypeEnum;
use App\Enums\GroupUserLevel;
use App\Models\Group;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\TransientToken;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Production resolves API users through the Hydra backed guard, the test environment defaults to "web".
    config(['sanctum.guard' => ['api']]);
});

/**
 * Lets Hydra answer the introspection of the bearer token with the given scopes.
 */
function fakeHydraToken(User $user, string $scope): array
{
    Http::fake([
        '*/admin/oauth2/introspect' => Http::response([
            'active' => true,
            'scope' => $scope,
            'client_id' => 'third-party-client',
            'sub' => $user->hashid,
            'exp' => now()->addHour()->timestamp,
            'iat' => now()->timestamp,
            'nbf' => now()->timestamp,
            'aud' => [],
            'iss' => 'http://identity.eurofurence.localhost/',
            'token_type' => 'Bearer',
            'token_use' => 'access_token',
        ]),
    ]);

    return ['Authorization' => 'Bearer some-opaque-token', 'Accept' => 'application/json'];
}

test('a transient sanctum token does not grant any scope', function () {
    $user = User::factory()->create()->withAccessToken(new TransientToken());

    expect($user->tokenCan('email'))->toBeFalse()
        ->and($user->scopeCheck('groups.read'))->toBeFalse()
        ->and($user->scopeCheck('groups.update'))->toBeFalse();
});

test('userinfo only returns the claims of the scopes on the access token', function () {
    $user = User::factory()->create();

    $response = $this->withHeaders(fakeHydraToken($user, 'openid'))->getJson(route('api.v1.userinfo'));

    $response->assertOk()->assertExactJson(['sub' => $user->hashid]);
});

test('userinfo returns email with the email scope', function () {
    $user = User::factory()->create();

    $response = $this->withHeaders(fakeHydraToken($user, 'openid email'))->getJson(route('api.v1.userinfo'));

    $response->assertOk()->assertJson(['sub' => $user->hashid, 'email' => $user->email]);
    $response->assertJsonMissingPath('name');
});

test('groups cannot be listed without the groups.read scope', function () {
    $user = User::factory()->create();

    $this->withHeaders(fakeHydraToken($user, 'openid'))->getJson(route('api.v1.groups.index'))->assertForbidden();
});

test('groups can be listed with the groups.read scope', function () {
    $user = User::factory()->create();

    $this->withHeaders(fakeHydraToken($user, 'openid groups.read'))->getJson(route('api.v1.groups.index'))->assertOk();
});

test('member emails need the view_full_staff_details scope', function () {
    $user = User::factory()->create();
    $group = Group::factory()->create(['type' => GroupTypeEnum::Department]);
    $group->users()->attach($user->id, ['level' => GroupUserLevel::Admin]);

    $response = $this->withHeaders(fakeHydraToken($user, 'openid groups.read'))
        ->getJson(route('api.v1.groups.users.index', $group));

    $response->assertOk();
    expect($response->json('data.0.email'))->toBeNull();
});

test('group admin cannot add members without a write scope', function () {
    $user = User::factory()->create();
    $invited = User::factory()->create();
    $group = Group::factory()->create();
    $group->users()->attach($user->id, ['level' => GroupUserLevel::Admin]);

    $this->withHeaders(fakeHydraToken($user, 'openid groups.read'))
        ->postJson(route('api.v1.groups.users.store', $group), ['email' => $invited->email, 'level' => 'member'])
        ->assertForbidden();

    expect($group->users()->find($invited->id))->toBeNull();
});

test('group admin can add members with the write scope', function (string $scope) {
    $user = User::factory()->create();
    $invited = User::factory()->create();
    $group = Group::factory()->create();
    $group->users()->attach($user->id, ['level' => GroupUserLevel::Admin]);

    $this->withHeaders(fakeHydraToken($user, 'openid groups.read ' . $scope))
        ->postJson(route('api.v1.groups.users.store', $group), ['email' => $invited->email, 'level' => 'member'])
        ->assertSuccessful();

    expect($group->users()->find($invited->id))->not->toBeNull();
})->with(['groups.update', 'groups.write']);

test('an admin cannot create groups through a token without a groups scope', function () {
    Role::findOrCreate('superadmin');
    $user = User::factory()->create();
    $user->assignRole('superadmin');

    $this->withHeaders(fakeHydraToken($user, 'openid'))
        ->postJson(route('api.v1.groups.store'), ['type' => 'none', 'name' => 'Testgroup'])
        ->assertForbidden();
});

test('an admin can create groups through a token with the groups.write scope', function () {
    Role::findOrCreate('superadmin');
    $user = User::factory()->create();
    $user->assignRole('superadmin');

    $this->withHeaders(fakeHydraToken($user, 'openid groups.write'))
        ->postJson(route('api.v1.groups.store'), ['type' => 'none', 'name' => 'Testgroup'])
        ->assertSuccessful();
});
