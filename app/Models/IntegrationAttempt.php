<?php

namespace App\Models;

use App\Process\Outbox;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One call to one of a company's other tools about one step of a case (module 11): saved in
 * the same write as the answer that owed it, and sent by the every-minute pass.
 *
 * One row for each call, not for each try. It counts its tries and keeps what came back last,
 * and carries the same key on every try so a tool that checks it drops a repeat. A call is a
 * post, a new ticket, which keeps the number the helpdesk gave it, or the close of one.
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

    /** The new ticket a close closes. */
    public function closes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'closes_attempt_id');
    }

    /** The close owed for a new ticket, once one is. */
    public function closedBy(): HasOne
    {
        return $this->hasOne(self::class, 'closes_attempt_id');
    }

    /**
     * Whether "Send again" can still get it there: given up on, and not the close of a ticket
     * the helpdesk opened without a number we could read, which no try can name.
     */
    public function mayBeSentAgain(): bool
    {
        return $this->status === self::Undelivered
            && ! ($this->verb === Outbox::CloseATicket && $this->closes?->status === self::Sent && $this->closes->ticket_number === null);
    }

    /** What it was, in the words the case shows: the post's words, or the ticket and its title. */
    public function whatWeSent(): string
    {
        $number = $this->verb === Outbox::CloseATicket ? $this->closes?->ticket_number : $this->ticket_number;

        return match ($this->verb) {
            Outbox::OpenATicket => 'New ticket'.($number === null ? '' : ' '.$number).': '.$this->message,
            Outbox::CloseATicket => 'Close ticket'.($number === null ? '' : ' '.$number).': '.$this->message,
            default => $this->message,
        };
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
