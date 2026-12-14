<?php

namespace App\Models;

use App\Process\Outbox;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One call to one of a company's other tools about one step of a case (module 11): saved in
 * the same write as the answer that owed it, and sent by the every-minute pass.
 *
 * One row for each call, not for each try. It counts its tries and keeps what came back last,
 * and carries the same key on every try so a tool that checks it drops a repeat.
 *
 * @see Outbox for when calls are owed, sent and tried again
 */
class IntegrationAttempt extends Model
{
    use BelongsToTenant;

    /** Owed and not tried yet, or put back by "Send again". */
    public const Waiting = 'waiting';

    public const Sent = 'sent';

    /** Refused or unanswered, and still being tried. */
    public const Failed = 'failed';

    /** Given up on: after the last try, or at once when the tool says the address is gone. */
    public const Undelivered = 'undelivered';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'attempted_at' => 'datetime',
        ];
    }

    public function case(): BelongsTo
    {
        return $this->belongsTo(ProcessCase::class, 'case_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(IntegrationConnection::class, 'connection_id');
    }

    /** Whether it got there, in words that claim only that the tool took it. */
    public function howItWent(): string
    {
        return match ($this->status) {
            self::Sent => 'Sent',
            self::Failed => 'Not sent yet — trying again',
            self::Undelivered => 'Not sent',
            default => 'Waiting to be sent',
        };
    }

    /** What the tool answered on the last try, or why there was no answer. */
    public function whatCameBack(): string
    {
        return trim(($this->http_status === null ? '' : $this->http_status.' ').$this->response_body);
    }
}
