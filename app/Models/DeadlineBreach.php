<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An exit's legal deadline for paying, missed, saved the moment the every-minute pass
 * noticed (module 13 step 2): one row for each step still waiting then.
 *
 * Written once and never changed. The deadline is the one that applied, so editing a
 * holiday or moving the last working day afterwards leaves it as it was.
 */
#[Fillable(['case_id', 'step_id', 'due_at', 'holder_user_id'])]
class DeadlineBreach extends Model
{
    use BelongsToTenant;

    public const CREATED_AT = 'detected_at';

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_at' => 'immutable_date',
            'detected_at' => 'immutable_datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ProcessCase::class, 'case_id');
    }

    /** Null where nothing was waiting when the deadline was missed. */
    public function step(): BelongsTo
    {
        return $this->belongsTo(ProcessStep::class, 'step_id');
    }

    /** Null where nobody had picked the step up. */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_user_id');
    }
}
