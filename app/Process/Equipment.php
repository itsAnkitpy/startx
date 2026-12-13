<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\EmployeeAsset;
use App\Models\EquipmentItem;
use App\Models\FormField;
use App\Models\IssuedDocument;
use App\Models\LetterSetup;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every write that moves a team's equipment (module 10 step 6): a tick on an onboarding's
 * get-ready step sets an item aside, account creation assigns what was set aside, "Assign
 * equipment" assigns one from the person's tab, and "Mark returned" frees it.
 *
 * Each locks the item and checks it again inside the write, as Snipe-IT's fix for two
 * checkouts at once does (P19, finding 21), and the database refuses a second open assignment
 * of one item for any door that forgets to.
 */
final class Equipment
{
    /**
     * What a step's equipment question offers, as `id => name`: the free items the role holding
     * the step keeps, with those this onboarding already set aside.
     *
     * @return array<int, string>
     */
    public function tickable(ProcessStep $step, ?ProcessCase $case): array
    {
        return EquipmentItem::query()
            ->where('role_id', $this->roleHolding($step))
            ->free($case)
            ->orderBy('asset_type')
            ->orderBy('tag')
            ->get()
            ->mapWithKeys(fn (EquipmentItem $item): array => [$item->getKey() => $item->name()])
            ->all();
    }

    /**
     * Set aside for the onboarding what its step's equipment questions tick, and free what that
     * role set aside for it before and is no longer ticked. Inside the write answering the step,
     * so a refusal leaves the step unanswered.
     *
     * @param  array<string, mixed>  $answers  what the step carries once answered
     */
    public function setAside(ProcessCase $case, ProcessStep $step, array $answers): void
    {
        $questions = (new StepForm)->fields($step)->where('type', FormField::Equipment);

        if ($questions->isEmpty()) {
            return;
        }

        $role = $this->roleHolding($step);
        $ticked = $questions
            ->flatMap(fn (FormField $question): array => (array) ($answers[$question->key] ?? []))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        $earlier = fn () => EquipmentItem::query()->where('set_aside_for', $case->getKey())->where('role_id', $role);

        // In one order, so two onboardings ticking the same two items cannot wait on each other.
        EquipmentItem::query()
            ->where(fn ($either) => $either->whereKey($ticked)->orWhere(fn ($ours) => $ours
                ->where('set_aside_for', $case->getKey())->where('role_id', $role)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $free = EquipmentItem::query()->whereKey($ticked)->where('role_id', $role)->free($case)->count();

        if ($free !== count($ticked)) {
            throw ProcessRefused::thatEquipmentIsNoLongerFree($step->name);
        }

        $earlier()->whereKeyNot($ticked)->update(['set_aside_for' => null]);
        EquipmentItem::query()->whereKey($ticked)->update(['set_aside_for' => $case->getKey()]);
    }

    /**
     * Assign the new employee what their onboarding set aside, dated the joining day, and issue
     * the Equipment receipt listing it (P14). Inside account creation's write, under the case's
     * lock. Nothing set aside issues nothing.
     *
     * @return Collection<int, EmployeeAsset>
     */
    public function assignTheSetAside(ProcessCase $case, User $person, string $joining, User $by): Collection
    {
        // Nothing else lends an item set aside for an open onboarding, and the database refuses
        // a second open assignment if anything ever does.
        $assigned = EquipmentItem::query()
            ->where('set_aside_for', $case->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->map(fn (EquipmentItem $item): EmployeeAsset => $this->lend($item, $person, $joining, $by));

        if ($assigned->isNotEmpty()) {
            $letter = new Letter;
            $receipt = $letter->issue($case, IssuedDocument::EquipmentReceipt, $letter->receiptPage($case, $assigned, LetterSetup::current()->around()), $by);

            DB::afterCommit(fn (): ?string => (new DocumentLinks)->send($case, naming: $receipt));
        }

        return $assigned;
    }

    /**
     * "Assign equipment" on the person's tab (P22): equipment they already hold on the day a
     * client goes live, or a replacement mid-job. Only an item the assigner's role keeps, free,
     * on a day already come.
     */
    public function assign(User $person, int $itemId, string $on, User $by): EmployeeAsset
    {
        $today = CarbonImmutable::now($person->tenant->timezone)->toDateString();

        if (CarbonImmutable::canBeCreatedFromFormat($on, 'Y-m-d') === false || $on > $today) {
            throw ProcessRefused::assignedOnADayToCome();
        }

        return DB::transaction(function () use ($person, $itemId, $on, $by): EmployeeAsset {
            $item = EquipmentItem::query()->whereKey($itemId)->lockForUpdate()->first();

            if ($item === null || ! EquipmentItem::rolesKeptBy($by)->contains((int) $item->role_id)) {
                throw ProcessRefused::notEquipmentYouKeep();
            }

            if (EquipmentItem::query()->whereKey($itemId)->free()->doesntExist()) {
                throw ProcessRefused::thatEquipmentIsNotFree($item->name());
            }

            return $this->lend($item, $person, $on, $by);
        });
    }

    /**
     * "Mark returned" (P23): today, by whoever presses it, with their note on its state if they
     * write one. Once: a second press finds it returned.
     */
    public function markReturned(EmployeeAsset $assignment, ?string $note, User $by): void
    {
        if ((int) $assignment->user_id === (int) $by->getKey()) {
            throw ProcessRefused::notYoursToMarkReturned(trim($assignment->asset_type.' '.$assignment->identifier));
        }

        if (! $this->mayLookAfter($assignment, $by)) {
            throw ProcessRefused::notEquipmentYouKeep();
        }

        $note = trim((string) $note);

        $returned = EmployeeAsset::query()
            ->whereKey($assignment->getKey())
            ->whereNull('returned_at')
            ->update([
                'returned_at' => CarbonImmutable::now($assignment->tenant->timezone)->toDateString(),
                'returned_to' => $by->getKey(),
                'return_condition_note' => $note === '' ? null : $note,
                'updated_at' => now(),
            ]);

        if ($returned === 0) {
            throw ProcessRefused::alreadyReturned(trim($assignment->asset_type.' '.$assignment->identifier));
        }
    }

    /**
     * Whoever holds the role keeping its item (P17). An assignment with no item, recorded
     * before the stock list or with its item since removed, is looked after by whoever may
     * change the person's record.
     *
     * Never the person holding it: returning their own would let their exit read them as
     * holding nothing and skip its equipment clearance, the one signature the product never
     * takes from the person it is about (security review, 9 December 2026).
     */
    public function mayLookAfter(EmployeeAsset $assignment, User $by): bool
    {
        if ((int) $assignment->user_id === (int) $by->getKey()) {
            return false;
        }

        return $assignment->item === null
            ? $by->can('update', $assignment->user)
            : EquipmentItem::rolesKeptBy($by)->contains((int) $assignment->item->role_id);
    }

    /** Remove a free item from the list (P21), under its lock so a tick cannot take it meanwhile. */
    public function remove(EquipmentItem $item, User $by): void
    {
        DB::transaction(function () use ($item, $by): void {
            $locked = EquipmentItem::query()->whereKey($item->getKey())->lockForUpdate()->first();

            if ($locked === null || ! EquipmentItem::rolesKeptBy($by)->contains((int) $locked->role_id)) {
                throw ProcessRefused::notEquipmentYouKeep();
            }

            if (EquipmentItem::query()->whereKey($item->getKey())->free()->doesntExist()) {
                throw ProcessRefused::onlyFreeEquipmentIsRemoved($locked->name());
            }

            $locked->delete();
        });
    }

    /** The assignment, copying the item's type and tag so it still says what was given once the item is gone (P21). */
    private function lend(EquipmentItem $item, User $person, string $on, User $by): EmployeeAsset
    {
        return $person->assets()->create([
            'item_id' => $item->getKey(),
            'asset_type' => $item->asset_type,
            'identifier' => $item->tag,
            'issued_at' => $on,
            'issued_by' => $by->getKey(),
        ]);
    }

    /** The role a step is held by, whose items its equipment question offers; none for a step no role holds. */
    private function roleHolding(ProcessStep $step): ?int
    {
        $key = $step->assignee_rule['role'] ?? null;
        $id = is_string($key) ? Role::query()->where('key', $key)->value('id') : null;

        return $id === null ? null : (int) $id;
    }
}
