<?php

namespace Tests\Feature\Staff;

use App\Enums\GroupTypeEnum;
use App\Enums\GroupUserLevel;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staffGroup = Group::factory()->create([
        'system_name' => 'staff',
        'type' => GroupTypeEnum::Automated,
        'name' => 'Staff',
        'slug' => 'staff',
    ]);
    $this->department = Group::factory()->create(['type' => GroupTypeEnum::Department]);
    $this->systemGroup = Group::factory()->create(['system_name' => 'nextcloud_admins', 'type' => GroupTypeEnum::Default]);

    $this->owner = User::factory()->create();
    $this->admin = User::factory()->create();
    $this->member = User::factory()->create();
    $this->staffer = User::factory()->create(); // staff, but no role in the department
    $this->outsider = User::factory()->create();

    $this->staffGroup->users()->sync(collect([$this->owner, $this->admin, $this->member, $this->staffer])
        ->mapWithKeys(fn ($u) => [$u->id => ['level' => GroupUserLevel::Member]])->all());
    $this->department->users()->sync([
        $this->owner->id => ['level' => GroupUserLevel::Owner],
        $this->admin->id => ['level' => GroupUserLevel::Admin],
        $this->member->id => ['level' => GroupUserLevel::Member],
    ]);
});

test('staff member without a role in the group cannot add members', function (string $who) {
    $this->actingAs($this->{$who}, 'staff');

    postJson(route('staff.groups.members.store', $this->department), ['email' => $this->outsider->email])->assertForbidden();
    postJson(route('staff.groups.members.store', $this->systemGroup), ['email' => $this->{$who}->email])->assertForbidden();

    expect($this->department->users()->find($this->outsider->id))->toBeNull()
        ->and($this->systemGroup->users()->count())->toBe(0);
})->with(['staffer', 'member']);

test('group admin can add members', function () {
    $this->actingAs($this->admin, 'staff');

    postJson(route('staff.groups.members.store', $this->department), ['email' => $this->outsider->email])
        ->assertRedirect(route('staff.groups.members.index', $this->department));

    expect($this->department->users()->find($this->outsider->id)->pivot->level)->toBe(GroupUserLevel::Member);
});

test('staff member without a role in the group cannot change or remove admins', function (string $who) {
    $this->actingAs($this->{$who}, 'staff');

    patchJson(route('staff.groups.members.update', ['group' => $this->department, 'member' => $this->admin]),
        ['level' => GroupUserLevel::Member->value])->assertForbidden();
    deleteJson(route('staff.groups.members.destroy', ['group' => $this->department, 'member' => $this->admin]))->assertForbidden();

    expect($this->department->users()->find($this->admin->id)->pivot->level)->toBe(GroupUserLevel::Admin);
})->with(['staffer', 'member']);

test('group admin cannot demote the owner or hand out the owner level', function () {
    $this->actingAs($this->admin, 'staff');

    patchJson(route('staff.groups.members.update', ['group' => $this->department, 'member' => $this->owner]),
        ['level' => GroupUserLevel::Member->value])->assertForbidden();
    patchJson(route('staff.groups.members.update', ['group' => $this->department, 'member' => $this->member]),
        ['level' => GroupUserLevel::Owner->value])->assertForbidden();
    deleteJson(route('staff.groups.members.destroy', ['group' => $this->department, 'member' => $this->owner]))->assertForbidden();

    expect($this->department->users()->find($this->owner->id)->pivot->level)->toBe(GroupUserLevel::Owner)
        ->and($this->department->users()->find($this->member->id)->pivot->level)->toBe(GroupUserLevel::Member);
});

test('owner can change levels and group admin can remove members', function () {
    $this->actingAs($this->owner, 'staff');
    patchJson(route('staff.groups.members.update', ['group' => $this->department, 'member' => $this->admin]),
        ['level' => GroupUserLevel::Owner->value])->assertRedirect();
    expect($this->department->users()->find($this->admin->id)->pivot->level)->toBe(GroupUserLevel::Owner);

    deleteJson(route('staff.groups.members.destroy', ['group' => $this->department, 'member' => $this->member]))->assertSuccessful();
    expect($this->department->users()->find($this->member->id))->toBeNull();
});

test('member list of a non department group is only visible to its members', function () {
    $this->actingAs($this->staffer, 'staff');

    getJson(route('staff.groups.members.index', $this->systemGroup))->assertForbidden();
});

test('a staff member without a role gets the same answer for members and non members', function () {
    $this->actingAs($this->staffer, 'staff');

    foreach ([$this->member, $this->outsider] as $target) {
        patchJson(route('staff.groups.members.update', ['group' => $this->department, 'member' => $target]),
            ['level' => GroupUserLevel::Member->value])->assertForbidden();
        deleteJson(route('staff.groups.members.destroy', ['group' => $this->department, 'member' => $target]))->assertForbidden();
    }
});
