<?php

namespace App\Policies;

use App\Enums\GroupUserLevel;
use App\Models\GroupUser;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * In every method $groupUser is the membership that is acted on, never the membership
 * of the acting user. What the acting user may do is derived from their own level in
 * the group (or its parent).
 */
class GroupUserPolicy
{
    use HandlesAuthorization;

    public function view(User $user, GroupUser $groupUser): bool
    {
        return $user->scopeCheck('groups.read') && ($groupUser->isMember() || $groupUser->group->parent?->isMember($user));
    }

    /**
     * @param  GroupUserLevel|null  $newLevel  level the membership is about to get
     */
    public function update(User $user, GroupUser $groupUser, ?GroupUserLevel $newLevel = null): bool
    {
        if (! $user->scopeCheck('groups.update') || ! $this->managesGroup($user, $groupUser)) {
            return false;
        }
        // Owners can only be changed, and the owner level only be handed out, by an owner or an admin of the parent group.
        if ($groupUser->level === GroupUserLevel::Owner || $newLevel === GroupUserLevel::Owner) {
            return $this->ownsGroup($user, $groupUser);
        }

        return true;
    }

    /**
     * @param  GroupUser  $groupUser  any membership of the group that gets a new member
     * @param  GroupUserLevel|null  $newLevel  level the new member is about to get
     */
    public function create(User $user, GroupUser $groupUser, ?GroupUserLevel $newLevel = null): bool
    {
        if (! $user->scopeCheck('groups.update') || ! $this->managesGroup($user, $groupUser)) {
            return false;
        }
        if ($newLevel === GroupUserLevel::Owner) {
            return $this->ownsGroup($user, $groupUser);
        }

        return true;
    }

    public function delete(User $user, GroupUser $groupUser): Response
    {
        // openapi.yml documents groups.delete for removing a member, the code always asked for groups.update. Take both.
        $hasScope = $user->scopeCheck('groups.update') || $user->scopeCheck('groups.delete');
        if (! $hasScope || ! $this->managesGroup($user, $groupUser)) {
            return Response::deny('Insufficient permissions, you cannot delete users.');
        }
        // Only said to callers who manage the group.
        if ($groupUser->level === GroupUserLevel::Owner) {
            return Response::deny('Owners cannot be removed from group.');
        }

        return Response::allow();
    }

    /**
     * Acting user is admin or owner of the group, or of its parent group.
     */
    private function managesGroup(User $user, GroupUser $groupUser): bool
    {
        $group = $groupUser->group;

        return $group->isAdmin($user) || (bool) $group->parent?->isAdmin($user);
    }

    /**
     * Acting user is owner of the group, or admin/owner of its parent group.
     */
    private function ownsGroup(User $user, GroupUser $groupUser): bool
    {
        $group = $groupUser->group;
        $ownLevel = $group->users()->find($user->id)?->pivot->level;

        return $ownLevel === GroupUserLevel::Owner || (bool) $group->parent?->isAdmin($user);
    }
}
