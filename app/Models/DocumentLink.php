<?php

namespace App\Models;

use App\Process\DocumentLinks;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One link sent to a leaver for the documents issued on her exit: one row per email sent
 * (P13), or per page opened at HR's desk for somebody with no personal email, which went to no
 * address and names whoever opened it (module 10.2, D2). One sent on WhatsApp keeps the number
 * in `sent_to` and its sender in `filled_in_by`, which is whoever at HR handed it over, at the
 * desk or on WhatsApp (step 4). Only the token's hash is kept, so this row opens nothing if it
 * leaks.
 *
 * No factory: the only way a row should come to exist is a link being sent.
 *
 * @see DocumentLinks for the rules it is opened and answered by
 */
#[Fillable(['case_id', 'token', 'sent_to', 'filled_in_by', 'expires_at'])]
class DocumentLink extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'superseded_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ProcessCase::class, 'case_id');
    }

    public function filledInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filled_in_by');
    }
}
