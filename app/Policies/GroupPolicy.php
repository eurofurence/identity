<?php

namespace App\Policies;

use App\Enums\GroupTypeEnum;
use App\Enums\GroupUserLevel;
use App\Models\Group;
use App\Models\GroupUser;
use App\Models\User;
use Auth;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class GroupPolicy
{
    use HandlesAuthorization;

    /**
     * View Any will be limited on the controller level to a users own groups or staff groups
     */
    public function viewAny(User $user): bool|Response
    {
        if (Auth::guard('admin')->check()) {
            return $user->can('admin.groups.view');
        }
        if (Auth::guard('web')->check() || Auth::guard('staff')->check()) {
            return true;
        }
        if (Auth::guard('api')->check()) {
            return $user->scopeCheck('groups.read');
        }

        // Handle Sanctum token authentication (auth:sanctum middleware)
        // When using Sanctum, no specific guard is active, so we check for API scopes
        if (auth()->check() && $user->currentAccessToken()) {
            if (! $user->scopeCheck('groups.read')) {
                return Response::deny('Insufficient permissions, groups.read is missing');
            }

            return true;
        }

        return true;
    }

    public function view(User $user, Group $group): Response
    {
        $inGroup = $user->inGroup($group->id);
        $isStaff = $user->isStaff();
        $staffException = ($group->type === GroupTypeEnum::Department || $group->type === GroupTypeEnum::Team) && $isStaff;
        $userPermission = $user->scopeCheck('groups.read');

        if ($inGroup || $staffException) {
            if ($userPermission === false) {
                return Response::deny('Insufficient permissions, groups.read is missing');
            }

            return Response::allow();
        }

        // Provide specific error messages based on the situation
        if (! $inGroup && ($group->type === GroupTypeEnum::Department || $group->type === GroupTypeEnum::Team)) {
            $staffGroup = Group::where('system_name', 'staff')->first();

            if (! $staffGroup) {
                return Response::deny('Staff group is not configured. Please contact administrator.');
            }

            if (! $isStaff) {
                return Response::deny('You must be a staff member to access this department/team.');
            }
        }

        return Response::deny('User is not a member of the group');
    }

    public function create(User $user): bool
    {
        if (! $user->can('admin.groups.create')) {
            return false;
        }

        // openapi.yml documents groups.create, which Hydra does not offer. A token that may change groups may create them.
        return Auth::guard('admin')->check() || $user->scopeCheck('groups.create') || $user->scopeCheck('groups.update');
    }

    public function update(User $user, Group $group): bool
    {
        if ($group->type === GroupTypeEnum::Automated) {
            return false;
        }
        $userAdminInGroup = GroupUser::whereUserId($user->id)
            ->whereGroupId($group->id)
            ->where(fn ($q) => $q->whereLevel(GroupUserLevel::Admin)->orWhere('level', GroupUserLevel::Owner))
            ->exists();
        $userAdminInParentGroup = GroupUser::whereUserId($user->id)
            ->whereGroupId($group->parent_id)
            ->where(fn ($q) => $q->whereLevel(GroupUserLevel::Admin)->orWhere('level', GroupUserLevel::Owner))
            ->exists();

        return (Auth::guard('admin')->check() && $user->can('admin.groups.update')) || (($userAdminInGroup || $userAdminInParentGroup) && $user->scopeCheck('groups.update'));
    }

    /**
     * Remove members: admin or owner of the group or its parent. openapi.yml documents groups.delete,
     * the code always asked for groups.update, so both are taken.
     */
    public function removeMembers(User $user, Group $group): Response
    {
        $hasScope = $user->scopeCheck('groups.update') || $user->scopeCheck('groups.delete');
        if ($hasScope && ($group->isAdmin($user) || $group->parent?->isAdmin($user))) {
            return Response::allow();
        }

        return Response::deny('Insufficient permissions, you cannot delete users.');
    }

    public function delete(User $user, Group $group): bool
    {
        if ($group->type !== GroupTypeEnum::Team) {
            return false;
        }
        $userOwnerInGroup = GroupUser::whereUserId($user->id)->whereGroupId($group->id)->whereLevel(GroupUserLevel::Owner)->exists();
        $userOwnerInParentGroup = GroupUser::whereUserId($user->id)->whereGroupId($group->parent_id)->whereLevel(GroupUserLevel::Owner)->exists();

        return (Auth::guard('admin')->check() && $user->can('admin.groups.delete')) || (($userOwnerInGroup || $userOwnerInParentGroup) && $user->scopeCheck('groups.delete'));
    }
}
