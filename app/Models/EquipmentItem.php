<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

/**
 * One tagged thing a team keeps, a laptop or a phone (module 10 step 6), named by the role that
 * keeps it, such as IT head (P17). Whoever holds that role looks after it.
 *
 * Free, set aside or with somebody is read, never stored (P13): with somebody is an open
 * assignment, and set aside is the mark naming an onboarding that is still open (P18). Things
 * with no tag, a mouse or a bag, are not kept here (P20). Repairs, wiping and stores are an IT
 * asset tool's, as {@see EmployeeAsset} says.
 */
#[Fillable(['role_id', 'asset_type', 'tag'])]
class EquipmentItem extends Model
{
    use BelongsToTenant;

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** The onboarding it was last ticked on, which holds it only while that is open. */
    public function setAsideFor(): BelongsTo
    {
        return $this->belongsTo(ProcessCase::class, 'set_aside_for');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EmployeeAsset::class, 'item_id');
    }

    public function openAssignment(): HasOne
    {
        return $this->hasOne(EmployeeAsset::class, 'item_id')->whereNull('returned_at');
    }

    /**
     * Neither with somebody nor set aside for an onboarding still open, other than `$for`,
     * where the onboarding asking may keep what it already holds.
     */
    public function scopeFree(Builder $query, ?ProcessCase $for = null): void
    {
        $query->whereDoesntHave('openAssignment')
            ->where(fn (Builder $free) => $free
                ->whereNull('set_aside_for')
                ->when($for, fn (Builder $ours) => $ours->orWhere('set_aside_for', $for->getKey()))
                ->orWhereHas('setAsideFor', fn (Builder $over) => $over
                    ->where(fn (Builder $ended) => $ended->whereNotNull('closed_at')->orWhereNotNull('cancelled_at'))));
    }

    /**
     * The roles a person keeps equipment through: every role they hold, anywhere in the
     * company, but the starter role every employee is given.
     *
     * ponytail: held anywhere, so the items are the whole company's; narrow by the grant's
     * part of the company when a client with several branches asks (P17).
     *
     * @return Collection<int, int>
     */
    public static function rolesKeptBy(User $person): Collection
    {
        return RoleAssignment::query()
            ->where('user_id', $person->getKey())
            ->whereHas('role', fn (Builder $role) => $role->where('key', '!=', Role::EmployeeKey))
            ->pluck('role_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
    }

    /** As a list and a receipt name it: "Laptop LAP-014". */
    public function name(): string
    {
        return $this->asset_type.' '.$this->tag;
    }
}
