<?php

namespace App\Policies;

use App\Authorization\Permission;
use App\Authorization\PermissionResolver;
use App\Models\ProcessTemplate;
use App\Models\User;

/**
 * Who may read and change the company's processes. Asked over the whole company, as its
 * connections are: one exit serves every branch, so somebody responsible for one branch would
 * otherwise be deciding who approves at all of them.
 */
class ProcessTemplatePolicy
{
    public function __construct(private readonly PermissionResolver $permissions) {}

    public function viewAny(User $user): bool
    {
        return $this->permissions->allowsEverywhere($user, Permission::ChangeProcesses);
    }

    public function view(User $user, ProcessTemplate $process): bool
    {
        return $this->viewAny($user);
    }

    /** Nobody: a company has one exit, one onboarding and one hiring request (proposal 11). */
    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, ProcessTemplate $process): bool
    {
        return $this->viewAny($user);
    }

    /** Nobody: a version that ran is what its cases are read against. */
    public function delete(User $user, ProcessTemplate $process): bool
    {
        return false;
    }
}
