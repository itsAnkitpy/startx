<?php

namespace App\Policies;

use App\Models\EquipmentItem;
use App\Models\User;

/**
 * A team's equipment, looked after by whoever holds the role that keeps it (module 10 step 6,
 * P17): the first screen opened by holding a role rather than by an action ticked on one, so
 * that the person holding a get-ready step and the person keeping its items cannot disagree.
 */
class EquipmentItemPolicy
{
    public function viewAny(User $user): bool
    {
        return EquipmentItem::rolesKeptBy($user)->isNotEmpty();
    }

    public function view(User $user, EquipmentItem $item): bool
    {
        return $this->keeps($user, $item);
    }

    /** Kept by one of their own roles, which the screen's form is the only list of. */
    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, EquipmentItem $item): bool
    {
        return $this->keeps($user, $item);
    }

    /** Only while free (P21): the assignments keep their own copy of its type and tag. */
    public function delete(User $user, EquipmentItem $item): bool
    {
        return $this->keeps($user, $item) && EquipmentItem::query()->whereKey($item->getKey())->free()->exists();
    }

    private function keeps(User $user, EquipmentItem $item): bool
    {
        return EquipmentItem::rolesKeptBy($user)->contains((int) $item->role_id);
    }
}
