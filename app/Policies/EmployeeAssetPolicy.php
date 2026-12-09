<?php

namespace App\Policies;

use App\Authorization\Permission;
use App\Authorization\PermissionResolver;
use App\Models\EmployeeAsset;
use App\Models\User;
use App\Process\Equipment;

/**
 * The equipment one person has had, read on their Equipment tab by whoever may see the person.
 *
 * Nothing is written through the model's own forms. "Assign equipment" and "Mark returned" ask
 * whether the role keeping the item is held (module 10 step 6, P17), inside the write
 * ({@see Equipment}), so these answer no.
 */
class EmployeeAssetPolicy
{
    public function __construct(private readonly PermissionResolver $permissions) {}

    public function viewAny(User $user): bool
    {
        return $this->permissions->allows($user, Permission::ViewPerson);
    }

    public function view(User $user, EmployeeAsset $assignment): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, EmployeeAsset $assignment): bool
    {
        return false;
    }

    public function delete(User $user, EmployeeAsset $assignment): bool
    {
        return false;
    }
}
