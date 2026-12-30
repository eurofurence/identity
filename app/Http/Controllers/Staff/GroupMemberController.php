<?php

namespace App\Http\Controllers\Staff;

use App\Enums\GroupUserLevel;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class GroupMemberController extends Controller
{
    public function index(Group $group, Request $request)
    {
        $this->authorize('view', $group);

        return Inertia::render('Staff/Groups/Tabs/MemberTab', [
            'group' => $group->loadCount('users')->only(['hashid', 'name', 'users_count', 'parent_id']),
            'parent' => $group->parent?->only(['hashid', 'name']),
            // Sort Owner, Admin, Moderator, Member and then by name
            'users' => $group->users()
                ->with([
                    'groups' => fn ($q) => $q->where('type', 'team')->where('parent_id', $group->id)->get(['id', 'name']),
                ])
                ->withPivot('level')->get(['id', 'name', 'profile_photo_path'])->map(fn ($user
                ) => [
                    'id' => $user->hashid,
                    'name' => $user->name,
                    'profile_photo_path' => (is_null($user->profile_photo_path)) ? null : Storage::drive('s3-avatars')->url($user->profile_photo_path),
                    'level' => $user->pivot->level,
                    'teams' => $user->groups->map(fn ($group) => [
                        'id' => $group->hashid,
                        'name' => $group->name,
                    ]),
                    'title' => $user->pivot->title,
                ])->sortBy(fn ($user) => [
                    $user['level'] === 'owner' ? 0 : 1,
                    $user['level'] === 'admin' ? 1 : 2,
                    $user['level'] === 'moderator' ? 2 : 3,
                    $user['name'],
                ]),
            'canEdit' => $request->user()->can('update', $group),
        ]);
    }

    public function store(Group $group, Request $request)
    {
        // Only admins/owners of the group (or its parent) may add members.
        $this->authorize('update', $group);

        $request->validate([
            'email' => 'required_without:user_id|nullable|email|exists:users,email',
            'user_id' => 'required_without:email|nullable|exists:users,id',
        ]);
        // look up by email
        if ($request->filled('email')) {
            $user = User::where('email', $request->email)->first();
            $field = 'email';
        } else {
            $user = User::find($request->user_id);
            $field = 'user_id';
        }
        // If null
        if (is_null($user)) {
            throw ValidationException::withMessages([$field => 'User not found']);
        }
        // If email not verified throw validationexception
        if (! $user->hasVerifiedEmail()) {
            throw ValidationException::withMessages([$field => 'User has not verified their email']);
        }
        // If user is already in the department throw validationexception
        if ($group->users->contains($user)) {
            throw ValidationException::withMessages([$field => 'User is already in the group']);
        }
        // Attach user to department
        $group->users()->attach($user, ['level' => GroupUserLevel::Member]);
        // If group has a parent, add them to the parent group
        if ($group->parent && ! $group->parent->users->contains($user)) {
            $group->parent->users()->syncWithoutDetaching([$user->id => ['level' => GroupUserLevel::Member]]);
        }

        return redirect()->route('staff.groups.members.index', $group);
    }

    public function edit(Group $group, User $member)
    {
        $this->authorize('update', $group);

        return Inertia::render('Staff/GroupMember/GroupMemberEdit', [
            'group' => $group,
            // Load pivot data
            'member' => $group->users()->where('user_id', $member->id)->select(['id', 'name'])->first(),
        ]);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function update(Group $group, User $member, Request $request)
    {
        $isAdminOfParentGroup = $group->parent?->isAdmin($request->user());
        if ($member->id == $request->user()->id && ! $isAdminOfParentGroup) {
            throw ValidationException::withMessages(['You cannot update your own level.']);
        }

        $data = $request->validate([
            'level' => ['required', new Enum(GroupUserLevel::class)],
        ]);

        // Caller first, so the answer does not tell who is in the group.
        $this->authorize('update', $group);
        // Membership that is changed. The policy derives the rights from the acting user's own level.
        $pivot = $group->users()->findOrFail($member->id)->pivot;
        $this->authorize('update', [$pivot, GroupUserLevel::from($data['level'])]);

        $pivot->update($data);

        return to_route('staff.groups.members.index', ['group' => $group->hashid()]);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function destroy(Group $group, User $member, Request $request)
    {
        if ($member->id === $request->user()->id && ! $group->parent?->isAdmin($request->user())) {
            throw ValidationException::withMessages(['You cannot remove yourself.']);
        }

        // Caller first, so the answer does not tell who is in the group.
        $this->authorize('removeMembers', $group);
        // Membership that is removed. The policy derives the rights from the acting user's own level.
        $pivot = $group->users()->findOrFail($member->id)->pivot;
        $this->authorize('delete', $pivot);
        $group->users()->detach($member);
        // If group has children, remove them from the children
        if ($group->children()->exists()) {
            $group->children->each(fn ($child) => $child->users()->detach($member));
        }
    }
}
