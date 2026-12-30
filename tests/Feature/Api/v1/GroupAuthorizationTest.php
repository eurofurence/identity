<?php

use App\Enums\GroupTypeEnum;
use App\Enums\GroupUserLevel;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class);

test('group update ignores fields a group admin may not change', function () {
    $other = Group::factory()->create();
    $group = Group::factory()->create(['type' => GroupTypeEnum::Department]);
    $user = Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.update']);
    $group->users()->sync([$user->id => ['level' => GroupUserLevel::Admin]]);

    putJson(route('api.v1.groups.update', $group), [
        'name' => 'Renamed',
        'type' => 'none',
        'system_name' => 'nextcloud_admins',
        'parent_id' => $other->id,
        'nextcloud_folder_name' => 'everything',
    ])->assertSuccessful();

    $group->refresh();
    expect($group->name)->toBe('Renamed')
        ->and($group->type)->toBe(GroupTypeEnum::Department)
        ->and($group->system_name)->toBeNull()
        ->and($group->parent_id)->toBeNull()
        ->and($group->nextcloud_folder_name)->toBeNull();
});

test('group admin cannot remove the owner', function () {
    $group = Group::factory()->create();
    $user = Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.update', 'groups.delete']);
    $owner = User::factory()->create();
    $group->users()->sync([
        $user->id => ['level' => GroupUserLevel::Admin],
        $owner->id => ['level' => GroupUserLevel::Owner],
    ]);

    deleteJson(route('api.v1.groups.users.destroy', ['group' => $group, 'user' => $owner]))->assertForbidden();

    expect($group->users()->find($owner->id))->not->toBeNull();
});

test('group member cannot remove other members', function () {
    $group = Group::factory()->create();
    $user = Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.update', 'groups.delete']);
    $admin = User::factory()->create();
    $group->users()->sync([
        $user->id => ['level' => GroupUserLevel::Member],
        $admin->id => ['level' => GroupUserLevel::Admin],
    ]);

    deleteJson(route('api.v1.groups.users.destroy', ['group' => $group, 'user' => $admin]))->assertForbidden();

    expect($group->users()->find($admin->id))->not->toBeNull();
});

test('group admin cannot add a member as owner', function () {
    $group = Group::factory()->create();
    $user = Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.update']);
    $invited = User::factory()->create();
    $group->users()->sync([$user->id => ['level' => GroupUserLevel::Admin]]);

    postJson(route('api.v1.groups.users.store', $group), ['email' => $invited->email, 'level' => 'owner'])
        ->assertForbidden();
});

test('removing a user who is not a member stays a no-op for a group admin', function () {
    $group = Group::factory()->create();
    $user = Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.update']);
    $stranger = User::factory()->create();
    $group->users()->sync([$user->id => ['level' => GroupUserLevel::Admin]]);

    deleteJson(route('api.v1.groups.users.destroy', ['group' => $group, 'user' => $stranger]))->assertNoContent();
});

test('removing a user who is not a member is forbidden for a plain member', function () {
    $group = Group::factory()->create();
    $user = Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.update']);
    $stranger = User::factory()->create();
    $group->users()->sync([$user->id => ['level' => GroupUserLevel::Member]]);

    deleteJson(route('api.v1.groups.users.destroy', ['group' => $group, 'user' => $stranger]))->assertForbidden();
});

test('group admin can remove a member with the groups.delete scope', function () {
    $group = Group::factory()->create();
    $user = Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.delete']);
    $member = User::factory()->create();
    $group->users()->sync([
        $user->id => ['level' => GroupUserLevel::Admin],
        $member->id => ['level' => GroupUserLevel::Member],
    ]);

    deleteJson(route('api.v1.groups.users.destroy', ['group' => $group, 'user' => $member]))->assertNoContent();
});

test('repeating a removal with the groups.delete scope stays a no-op', function () {
    $group = Group::factory()->create();
    $user = Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.delete']);
    $stranger = User::factory()->create();
    $group->users()->sync([$user->id => ['level' => GroupUserLevel::Admin]]);

    deleteJson(route('api.v1.groups.users.destroy', ['group' => $group, 'user' => $stranger]))->assertNoContent();
});

test('an outsider gets the same answer for owner, member and non-member', function () {
    $group = Group::factory()->create();
    Sanctum::actingAs(User::factory()->create(), ['groups.read', 'groups.update']);
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $stranger = User::factory()->create();
    $group->users()->sync([
        $owner->id => ['level' => GroupUserLevel::Owner],
        $member->id => ['level' => GroupUserLevel::Member],
    ]);

    $answers = collect([$owner, $member, $stranger])->map(function ($target) use ($group) {
        $response = deleteJson(route('api.v1.groups.users.destroy', ['group' => $group, 'user' => $target]));
        $response->assertForbidden();

        return $response->json('message');
    });

    expect($answers->unique())->toHaveCount(1);
    expect($group->users()->count())->toBe(2);
});
