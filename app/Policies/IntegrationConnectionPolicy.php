<?php

namespace App\Policies;

use App\Authorization\Permission;
use App\Authorization\PermissionResolver;
use App\Models\IntegrationConnection;
use App\Models\User;

/**
 * Every question is about an action, never about a role.
 *
 * Asked over the whole company, as the letters are: one connection serves every branch, so
 * somebody responsible for one branch would otherwise be choosing where every branch's exits
 * are posted.
 */
class IntegrationConnectionPolicy
{
    public function __construct(private readonly PermissionResolver $permissions) {}

    public function viewAny(User $user): bool
    {
        return $this->permissions->allowsEverywhere($user, Permission::ManageConnections);
    }

    public function view(User $user, IntegrationConnection $connection): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, IntegrationConnection $connection): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Nobody at step 1. A step's action names a connection, and every post made through it
     * is on some case's record; a client who no longer wants the posts asks us to take the
     * action off the step, as they asked us to put it on.
     */
    public function delete(User $user, IntegrationConnection $connection): bool
    {
        return false;
    }
}
