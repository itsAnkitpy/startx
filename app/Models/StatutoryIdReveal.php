<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Somebody was shown a whole tax or bank number, and when (module 10 step 5). Written when
 * "Show the whole number" opens, listed under "Who has looked", and never changed or removed:
 * the database refuses both.
 */
#[Fillable(['employee_statutory_id', 'user_id', 'type', 'looked_by'])]
class StatutoryIdReveal extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function lookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'looked_by');
    }
}
