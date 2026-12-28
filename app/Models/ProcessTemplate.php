<?php

namespace App\Models;

use App\Exceptions\ProcessRefused;
use App\Process\DraftSteps;
use App\Process\PublishCheck;
use App\Process\StarterProcesses;
use App\Tenancy\BelongsToTenant;
use Database\Factories\ProcessTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One version of one client's process — their exit, their onboarding, their hiring
 * request.
 *
 * A version is a row, not a number on a row. Editing a published process writes the
 * next version as a fresh set of rows and leaves the old ones untouched, so a case that
 * opened last week can simply point at the row it opened on and read the process from
 * there for as long as it runs. Nothing is copied onto the case and nothing can drift,
 * because the thing the case points at cannot change.
 *
 * `key` is what stays the same across versions; `name` is the client's own words and is
 * theirs to rename at any time.
 */
/*
 * `version` and `status` are deliberately absent from what a form may fill. Both are
 * the engine's own answers — the version comes from counting what already exists, and
 * the status changes only by going live or being retired, each of which is an act with
 * checks behind it. Who made it live and when are written by that same act, and who last saved
 * a draft by {@see DraftSteps}. The same reason
 * a case's closing date is not fillable either.
 */
#[Fillable(['key', 'name', 'subject_kind'])]
class ProcessTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ProcessTemplateFactory> */
    use HasFactory;

    /**
     * A draft can be edited and cannot be run. A published version can be run and cannot
     * be edited. An archived one can do neither and stays readable, because cases that
     * ran on it are still being read.
     */
    public const Draft = 'draft';

    public const Published = 'published';

    public const Archived = 'archived';

    public const Statuses = [self::Draft, self::Published, self::Archived];

    /**
     * What the process is about. An exit is about an employee, so the case cannot open
     * without one. An onboarding is about a candidate who has no account until that
     * process's own last step creates one. A hiring request is about a vacant position
     * and about nobody at all.
     */
    public const SubjectKinds = ['employee', 'candidate', 'none'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'made_live_at' => 'immutable_datetime',
        ];
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ProcessStep::class, 'template_id')->orderBy('sequence');
    }

    public function cases(): HasMany
    {
        return $this->hasMany(ProcessCase::class, 'template_id');
    }

    /** Whoever pressed "Make live". Nobody on one our own command or seeder made live. */
    public function madeLiveBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_live_by');
    }

    /** Whoever last saved this draft. Nobody on one opened and not saved yet. */
    public function savedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saved_by');
    }

    /**
     * Make this version live: check it is fit to run, make its draft questions live with it,
     * retire the version it replaces, and freeze its steps for good.
     *
     * **The questions go with it** (module 12, proposal 12). A step could otherwise go live
     * waiting for an answer nobody is asked for yet. All of it or none of it.
     *
     * The freeze itself is not done here — the database refuses a change to a live
     * version's steps, because the whole protection a running case has is that the
     * version it points at cannot change, and a rule only this method applies is one an
     * import or a console command walks straight round.
     *
     * The order inside the transaction matters, the same way it does when a job row is
     * withdrawn. One process has one live version, enforced by the database, so the
     * previous one is retired before this one is made live rather than after.
     */
    public function publish(?User $by = null): void
    {
        DB::transaction(function () use ($by): void {
            // Read under a lock rather than off this copy, so of two people pressing the
            // button together the second is refused instead of recorded over the first.
            $status = (string) static::query()->whereKey($this->getKey())->lockForUpdate()->value('status');

            if ($status !== self::Draft) {
                throw ProcessRefused::onlyADraftGoesLive($this->name, $this->version, $status);
            }

            $problems = (new PublishCheck($this))->problems();

            if ($problems !== []) {
                throw ProcessRefused::cannotPublish($this->name, $this->version, $problems);
            }

            $this->steps->pluck('form')->filter()
                ->where('status', FormDefinition::Draft)
                ->unique(fn (FormDefinition $form): int => (int) $form->getKey())
                ->each(fn (FormDefinition $form) => $form->publish());

            static::query()
                ->where('key', $this->key)
                ->where('status', self::Published)
                ->whereKeyNot($this->getKey())
                ->update(['status' => self::Archived]);

            $this->status = self::Published;
            $this->made_live_at = now();
            $this->made_live_by = $by?->getKey();
            $this->save();
        });
    }

    /**
     * Start the next version of this process as a draft, with this version's steps
     * copied into it and this version left exactly as it is.
     *
     * This is what editing a live process means here. Anjali changes the approver on
     * Meridian's exit and gets a fresh set of rows to work on; Rakesh's exit, already
     * running, carries on reading the version it opened on and notices nothing. Nothing
     * moves a running case onto the new version, which is a decision rather than an
     * omission — the reasoning is in this module's plan.
     */
    public function draftNextVersion(): self
    {
        if ($this->status === self::Draft) {
            throw ProcessRefused::aDraftIsEditedInPlace($this->name, $this->version);
        }

        // One unfinished draft at a time. Two clicks on the edit button used to make two
        // copies of the live version, and then whichever was made live second won:
        // Anjali fixes the approver on the first and switches it on, somebody switches
        // the second one on a week later, and her fix is silently back to what it was.
        $unfinished = static::query()->where('key', $this->key)->where('status', self::Draft)->first();

        if ($unfinished !== null) {
            throw ProcessRefused::anUnfinishedDraftAlreadyExists($this->name, $unfinished->version);
        }

        return DB::transaction(function (): self {
            // Copied rather than listed column by column, the same way the steps below
            // are, so a column added to this table later carries into the next version
            // instead of quietly not.
            $draft = $this->replicate(['tenant_id', 'made_live_at', 'made_live_by', 'saved_by']);
            $draft->version = (int) static::query()->where('key', $this->key)->max('version') + 1;
            $draft->status = self::Draft;
            $draft->save();

            foreach ($this->steps as $step) {
                // The tenant is left off so it is stamped from the client company in
                // scope, rather than carried across by a copy nobody checked.
                $copy = $step->replicate(['tenant_id', 'template_id']);
                $copy->template_id = $draft->getKey();
                $copy->save();
            }

            return $draft;
        });
    }

    /** The version in use now, or null on a process never made live. */
    public function liveVersion(): ?self
    {
        return static::query()->where('key', $this->key)->where('status', self::Published)->first();
    }

    /** The version being written, or null. There is one at most: {@see draftNextVersion()}. */
    public function unfinishedDraft(): ?self
    {
        return static::query()->where('key', $this->key)->where('status', self::Draft)->first();
    }

    /**
     * The draft somebody edits: the unfinished one where there is one, whoever began it, and
     * otherwise the next version of what is live now. That may not be this one: a page left
     * open since before a colleague made a newer version live still holds the one it replaced,
     * and copying that would quietly undo what they changed.
     */
    public function draftToEdit(): self
    {
        return DB::transaction(function (): self {
            // Held while it looks, so two people pressing "Edit" together share one draft
            // instead of the second being refused. Newest first, the order going live takes
            // them in, so that neither waits on the other for ever.
            static::query()->where('key', $this->key)->orderByDesc('id')->lockForUpdate()->pluck('id');

            return $this->unfinishedDraft() ?? ($this->liveVersion() ?? $this)->draftNextVersion();
        });
    }

    /**
     * Throw this draft away. What is live is not touched.
     *
     * Refused where nothing is live, because a company has one of each process and nothing
     * would add it back. {@see resetToReadyMade()} is the way to start that one again.
     */
    public function discard(): void
    {
        DB::transaction(function (): void {
            $this->holdAsADraft();

            if ($this->liveVersion() === null) {
                throw ProcessRefused::theOnlyVersionStays($this->name);
            }

            $this->emptyOut();
            $this->delete();
        });
    }

    /**
     * Put the ready-made steps and questions into this process's draft, in place of whatever it
     * holds, and hand that draft back. What is live is not touched.
     */
    public function resetToReadyMade(User $by): self
    {
        return DB::transaction(function () use ($by): self {
            $draft = $this->draftToEdit();
            $draft->holdAsADraft();
            $draft->emptyOut();

            StarterProcesses::fill($draft);
            $draft->wasSavedBy($by);

            return $draft;
        });
    }

    /** Who saved it and when, for whoever saves next. Touched, because the steps are other rows. */
    public function wasSavedBy(User $by): void
    {
        $this->saved_by = $by->getKey();
        $this->touch();
    }

    /**
     * Lock this row for the rest of the transaction, refusing anything no longer a draft: a
     * colleague may have made it live, or thrown it away, since this copy was read.
     */
    public function holdAsADraft(): void
    {
        $status = static::query()->whereKey($this->getKey())->lockForUpdate()->value('status');

        if ($status !== self::Draft) {
            throw ProcessRefused::noLongerADraft($this->name, $this->version);
        }
    }

    /** Take every step off this draft, with the questions written only for it. */
    private function emptyOut(): void
    {
        $forms = $this->steps()->pluck('form_definition_id')->filter()->all();

        $this->steps()->delete();
        $this->unsetRelation('steps');
        self::dropTheUnasked($forms);
    }

    /**
     * Delete those of these questions that are still a draft and that no step asks any more.
     * Questions a live version asks, or another process, stay: a new draft points at the live
     * version's own.
     *
     * @param  array<int>  $forms
     */
    public static function dropTheUnasked(array $forms): void
    {
        FormDefinition::query()
            ->whereKey($forms)
            ->where('status', FormDefinition::Draft)
            ->whereNotIn('id', ProcessStep::query()->whereNotNull('form_definition_id')->select('form_definition_id'))
            ->delete();
    }
}
