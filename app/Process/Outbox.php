<?php

namespace App\Process;

use App\Models\IntegrationAttempt;
use App\Models\IntegrationConnection;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Notifications\Sender;
use App\Notifications\TryingAgain;
use App\Notifications\Wording;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The calls a case owes a company's other tools (module 11): saved in the same write as the
 * answer that owes them, and sent by the every-minute pass. The industry calls it the outbox.
 *
 * **Saved with the answer, sent later.** A call exists if and only if the answer does, and the
 * answer never waits on somebody else's server: a failed call is shown on the case and never
 * holds the step. A step's opening or completing actions owe three kinds of call:
 * - a post, `{"action": "webhook.post", "connection": "hr-channel", "message": "…"}`;
 * - a new ticket, `{"action": "ticket.create", "connection": "helpdesk", "title": "…", "details": "…"}`,
 *   which keeps the number the helpdesk gives back;
 * - the close of every ticket a step opened on the case, `{"action": "ticket.close"}`, that step
 *   being its own unless it says `"opened_by_step": 2`. A close waits for its ticket's number.
 * A case withdrawn or turned down also owes the close of every ticket it opened still open.
 * The step gives only the words; the connection says how its tool lays them out.
 *
 * **Tried as a message is**: 15 seconds to answer, then again after 5, 30 and 120 minutes, and
 * given up with "Send again" on the case. Every failure is tried again, timeouts included,
 * except "410 Gone", which the Standard Webhooks specification says means stop. The same key
 * goes on every try, as `webhook-id` for a webhook and `Idempotency-Key` for an API, so a tool
 * that checks it drops the repeat. Most helpdesks do not, so a timeout can rarely open a
 * second ticket.
 */
final class Outbox
{
    public const Post = 'webhook.post';

    public const OpenATicket = 'ticket.create';

    public const CloseATicket = 'ticket.close';

    /** On a new ticket raised as a step opens: the helpdesk closing it approves that step (step 3). */
    public const ApprovesWhenClosed = 'approves_when_closed';

    /** Seconds a tool has to answer one call. */
    private const SecondsToAnswer = 15;

    /** How much of what a tool answered is worth keeping. */
    private const RoomForAnAnswer = 500;

    /**
     * A ticket number as helpdesks give one: Freshservice's 4512, Jira's IT-24, ServiceNow's
     * sys_id. Anything else, such as `../users`, could move the close to another address.
     */
    private const ATicketNumber = '/^[A-Za-z0-9_-]{1,64}$/';

    /**
     * Save the calls owed by a step that has just opened, or just been finished, as its actions
     * say. Called inside the write that opens or finishes it.
     *
     * @param  bool  $opened  true as the step opens, false as it is finished
     */
    public function owe(ProcessCase $case, ProcessStep $step, bool $opened): void
    {
        $type = $opened ? 'step.opened' : 'step.completed';

        foreach ((array) ($opened ? $step->on_open : $step->on_complete) as $action) {
            match ($action['action'] ?? null) {
                self::Post, self::OpenATicket => $this->oweACall($case, $step, $type, $action),
                self::CloseATicket => $this->oweTheCloses($case, $step, $type, $action),
                default => null,
            };
        }
    }

    /**
     * A post, or a new ticket, to the connection the action names.
     *
     * A connection the company has not set up yet is passed over: the action waits on its
     * steps until somebody pastes the address. One set up as the wrong kind, a ticket to a
     * channel or a post to a helpdesk, and words that come out empty, are passed over with a
     * line in the log, as a message with no wording is. None is a reason to fail the answer
     * somebody just gave.
     *
     * @param  array<string, mixed>  $action
     */
    private function oweACall(ProcessCase $case, ProcessStep $step, string $type, array $action): void
    {
        $verb = $action['action'];
        $connection = IntegrationConnection::query()->where('key', (string) ($action['connection'] ?? ''))->first();

        if (! $connection instanceof IntegrationConnection) {
            return;
        }

        $facts = [
            ...(new Sender)->factsAbout($case, $connection->name, null),
            'step.name' => $step->name,
            'case.person_name' => (string) $case->personName(),
            'case.last_working_day' => $case->statutory_from?->format('j F Y') ?? '',
        ];

        $filledIn = fn (string $words): string => trim(Wording::filledIn((string) ($action[$words] ?? ''), $facts));
        $words = $filledIn($verb === self::Post ? 'message' : 'title');
        $rightKind = ($connection->adapter === 'helpdesk') === ($verb === self::OpenATicket);

        if ($words === '' || ! $rightKind) {
            Log::warning($rightKind ? 'A call came out with no words in it and was not owed.' : 'A call named a connection of the wrong kind and was not owed.', [
                'case' => $case->getKey(),
                'step' => $step->sequence,
                'connection' => $connection->key,
            ]);

            return;
        }

        $this->save($case, $step, $type, $connection->getKey(), $verb, $words,
            $verb === self::Post ? ['text' => $words] : ['title' => $words, 'details' => $filledIn('details')],
            approvesWhenClosed: $verb === self::OpenATicket && $type === 'step.opened' && ($action[self::ApprovesWhenClosed] ?? false) === true);
    }

    /**
     * A close for every ticket the named step opened on this case and nothing has closed yet:
     * two, when a send-back reopened it and it opened a second. Each goes to the connection its
     * ticket went to, and waits for that ticket's number.
     *
     * @param  array<string, mixed>  $action
     */
    private function oweTheCloses(ProcessCase $case, ProcessStep $step, string $type, array $action): void
    {
        $this->stillOpen($case)
            ->where('step_sequence', (int) ($action['opened_by_step'] ?? $step->sequence))
            ->get()
            ->each(fn (IntegrationAttempt $ticket) => $this->save(
                $case, $step, $type, $ticket->connection_id, self::CloseATicket, $ticket->message, ['title' => $ticket->message], $ticket->getKey(),
            ));
    }

    /**
     * A close for every ticket the case opened that nothing has closed, as it ends early: a
     * resignation withdrawn or a case turned down leaves IT nothing to do on it. Not as a case
     * finishes, when a ticket still open is one the company leaves IT to close by hand
     * (Ankit, 14 December 2026). Each is owed by the step that opened its ticket, and waits
     * for its number as any close does. Called inside the write that ends the case.
     */
    public function closeWhatItOpened(ProcessCase $case): void
    {
        $steps = $case->template->steps->keyBy('sequence');

        $this->stillOpen($case)->get()->each(fn (IntegrationAttempt $ticket) => $this->save(
            $case, $steps[$ticket->step_sequence], 'case.ended', $ticket->connection_id, self::CloseATicket, $ticket->message, ['title' => $ticket->message], $ticket->getKey(),
        ));
    }

    /**
     * Every ticket opened on this case that no close is owed for yet, and that its helpdesk has
     * not told us is closed (step 3), oldest first.
     *
     * @return Builder<IntegrationAttempt>
     */
    private function stillOpen(ProcessCase $case): Builder
    {
        return IntegrationAttempt::query()
            ->where('case_id', $case->getKey())
            ->where('verb', self::OpenATicket)
            ->whereNull('closed_in_helpdesk_at')
            ->whereDoesntHave('closedBy')
            ->orderBy('id');
    }

    /**
     * One call, owed. Its payload is the Standard Webhooks envelope around the words, never what
     * the tool is sent: that is laid out at each try, and may carry the sign-in.
     *
     * @param  array<string, string>  $words
     * @param  bool  $approvesWhenClosed  a new ticket raised as its step opens, which the step waits on (step 3)
     */
    private function save(ProcessCase $case, ProcessStep $step, string $type, int $connection, string $verb, string $message, array $words, ?int $closes = null, bool $approvesWhenClosed = false): void
    {
        (new IntegrationAttempt)->forceFill([
            'case_id' => $case->getKey(),
            'step_sequence' => $step->sequence,
            'connection_id' => $connection,
            'verb' => $verb,
            'closes_attempt_id' => $closes,
            'approves_when_closed' => $approvesWhenClosed,
            'idempotency_key' => (string) Str::uuid(),
            'message' => $message,
            'request_payload' => [
                'type' => $type,
                'timestamp' => now()->toIso8601String(),
                'data' => [
                    'case' => '#'.$case->number,
                    'step' => $step->name,
                    ...$words,
                ],
            ],
            'status' => IntegrationAttempt::Waiting,
        ])->save();
    }

    /**
     * The tickets with this number that this helpdesk opened (step 3), oldest first, without
     * their cases: the engine holds those still before reading them.
     *
     * @return Collection<int, IntegrationAttempt>
     */
    public function ticketsNumbered(IntegrationConnection $helpdesk, string $number): Collection
    {
        // ponytail: no index on the number; a company's calls are few. Add one beside the
        // connection if a helpdesk's call comes back slow.
        return IntegrationAttempt::query()
            ->where('connection_id', $helpdesk->getKey())
            ->where('verb', self::OpenATicket)
            ->where('ticket_number', $number)
            ->orderBy('id')
            ->get();
    }

    /**
     * Whether a closed ticket approves its step now (step 3): raised as the step opened by an
     * action saying `"approves_when_closed": true`, which the ticket's own row keeps, the newest
     * such ticket that step raised on its case through this helpdesk, and the step still waiting.
     *
     * A heads-up ticket, one raised as the step finished, one from before a send-back reopened
     * the step, and one whose step or case is already done are each a close with nothing to do:
     * our own close of it calling back, a withdrawn exit's tickets, and the helpdesk's own
     * repeats among them.
     */
    public function isWaitedOn(IntegrationAttempt $ticket): bool
    {
        // ponytail: a step raising two tickets to wait on in one helpdesk as it opens waits only
        // on the newer. Tell one opening's tickets apart if a step ever needs both.
        return $ticket->approves_when_closed
            && ! IntegrationAttempt::query()
                ->where('case_id', $ticket->case_id)
                ->where('step_sequence', $ticket->step_sequence)
                ->where('connection_id', $ticket->connection_id)
                ->where('approves_when_closed', true)
                ->where('id', '>', $ticket->getKey())
                ->exists()
            && (new AvailableSteps)->for($ticket->case)->contains(fn (AvailableStep $waiting): bool => $waiting->step->sequence === $ticket->step_sequence);
    }

    /**
     * Every call in the company in scope whose next try is due, each ready to be sent in its own
     * write beside the messages of the same pass.
     *
     * @return list<Closure(): IntegrationAttempt>
     */
    public function owed(): array
    {
        return IntegrationAttempt::query()
            ->whereIn('status', [IntegrationAttempt::Waiting, IntegrationAttempt::Failed])
            ->with('connection')
            ->orderBy('id')
            ->get()
            ->filter(fn (IntegrationAttempt $call) => $call->status === IntegrationAttempt::Waiting
                || $call->attempted_at->addMinutes(TryingAgain::After[$call->attempt_no - 1] ?? 0)->lessThanOrEqualTo(now()))
            ->map(fn (IntegrationAttempt $call) => fn () => $this->send($call))
            ->values()
            ->all();
    }

    /**
     * Put every call on this case that was given up on, and can still get there, back in line
     * for the next pass, as sent the first time: the same words and the same key, to the
     * address the connection has now. "Send again" on the case, once the address is mended.
     *
     * @return int how many were put back
     */
    public function sendAgain(ProcessCase $case): int
    {
        $again = IntegrationAttempt::query()
            ->where('case_id', $case->getKey())
            ->where('status', IntegrationAttempt::Undelivered)
            ->with('closes')
            ->get()
            ->filter->mayBeSentAgain();

        return IntegrationAttempt::query()
            ->whereKey($again->modelKeys())
            ->update(['status' => IntegrationAttempt::Waiting, 'attempt_no' => 0, 'updated_at' => now()]);
    }

    /**
     * Make one try, and say on the row how it went. Nothing escapes: a tool that is down must
     * not stop the rest of the pass, and the row is what says so.
     *
     * A close goes only once its ticket has a number. Until the ticket is opened it waits, and
     * that is no try; once the ticket is given up on, it is given up on too, beside it, and
     * "Send again" sends both in order. A ticket opened with no number we can read cannot be
     * closed from here: its close is given up on, and "Send again" leaves it.
     */
    private function send(IntegrationAttempt $call): IntegrationAttempt
    {
        $ticket = null;

        if ($call->verb === self::CloseATicket) {
            // Read now: it may have been opened earlier in this same pass.
            $opened = $call->closes()->sole();

            if (in_array($opened->status, [IntegrationAttempt::Waiting, IntegrationAttempt::Failed], true)) {
                return $call;
            }

            if ($opened->ticket_number === null) {
                $call->forceFill([
                    'status' => IntegrationAttempt::Undelivered,
                    'response_body' => $opened->status === IntegrationAttempt::Sent
                        ? 'The helpdesk gave back no ticket number we could read when the ticket was opened, so it cannot be closed from here. Close it in the helpdesk.'
                        : 'Not sent, because the ticket it closes could not be opened.',
                ])->save();

                return $call;
            }

            $ticket = $opened->ticket_number;
        }

        $connection = $call->connection;
        $call->attempt_no++;
        $call->attempted_at = now();

        try {
            [$method, $address, $body] = $this->request($connection, $call, $ticket);

            $host = (string) parse_url($address, PHP_URL_HOST);
            $port = parse_url($address, PHP_URL_PORT) ?? 443;
            $ip = IntegrationConnection::publicIpOf($address);

            $request = Http::timeout(self::SecondsToAnswer)
                ->connectTimeout(self::SecondsToAnswer)
                // A redirect would be a second address nobody checked.
                ->withoutRedirecting()
                // To the IP just checked, not to a second lookup of the name.
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]])
                ->withHeaders(['webhook-id' => $call->idempotency_key, 'Idempotency-Key' => $call->idempotency_key]);

            $signIn = (array) $connection->credentials;
            $request = match ($signIn['by'] ?? null) {
                'user' => $request->withBasicAuth((string) $signIn['user'], (string) $signIn['secret']),
                'header' => $request->withHeaders([(string) $signIn['header'] => (string) $signIn['secret']]),
                default => $request,
            };

            $response = $request->send($method, $address, ['json' => $body]);

            $call->http_status = $response->status();
            $call->response_body = $this->kept($connection, $response->body());
            $call->status = match (true) {
                $response->successful() => IntegrationAttempt::Sent,
                $response->status() === 410 => IntegrationAttempt::Undelivered,
                default => IntegrationAttempt::Failed,
            };

            if ($call->status === IntegrationAttempt::Sent && $call->verb === self::OpenATicket) {
                $number = data_get($response->json(), (string) ($connection->ticket_settings['number_at'] ?? ''));
                $call->ticket_number = (is_int($number) || is_string($number)) && preg_match(self::ATicketNumber, (string) $number) === 1
                    ? (string) $number
                    : null;
            }
        } catch (Throwable $noAnswer) {
            $call->http_status = null;
            $call->response_body = $this->kept($connection, $noAnswer->getMessage());
            $call->status = IntegrationAttempt::Failed;
        }

        if ($call->status === IntegrationAttempt::Failed && $call->attempt_no > count(TryingAgain::After)) {
            $call->status = IntegrationAttempt::Undelivered;
        }

        $call->save();

        return $call;
    }

    /**
     * The method, the address and the body of one try, laid out as the connection says at this
     * try, so settings mended after a refusal are used by "Send again". A post goes to the
     * pasted address; a new ticket goes there too, in the helpdesk's layout; a close goes to
     * the close address with the ticket's number in it.
     *
     * @return array{string, string, array<mixed>}
     */
    private function request(IntegrationConnection $connection, IntegrationAttempt $call, ?string $ticket): array
    {
        if ($call->verb === self::Post) {
            return ['POST', (string) $connection->address, $this->shaped($connection->adapter, $call)];
        }

        $settings = (array) $connection->ticket_settings;
        $words = [
            'ticket.title' => $call->message,
            'ticket.details' => (string) ($call->request_payload['data']['details'] ?? ''),
            'ticket.number' => (string) $ticket,
        ];

        return $call->verb === self::OpenATicket
            ? ['POST', (string) $connection->address, $this->laidOut((string) ($settings['open'] ?? ''), $words)]
            : [
                strtoupper((string) ($settings['close_method'] ?? '')),
                Wording::filledIn((string) ($settings['close_address'] ?? ''), ['ticket.number' => (string) $ticket]),
                $this->laidOut((string) ($settings['close'] ?? ''), $words),
            ];
    }

    /**
     * The helpdesk's own layout with our words in its blanks. The layout is read first and the
     * words put into its text values after, so a name with a quote mark in it stays words and
     * never changes the layout. A number in the layout, such as a priority, stays a number.
     *
     * @param  array<string, string>  $words
     * @return array<mixed>
     */
    private function laidOut(string $layout, array $words): array
    {
        $body = json_decode($layout, true);

        if (! is_array($body) || $body === []) {
            throw new InvalidArgumentException('This connection has no ticket layout. Check it is set up as a helpdesk.');
        }

        array_walk_recursive($body, function (mixed &$value) use ($words): void {
            if (is_string($value)) {
                $value = Wording::filledIn($value, $words);
            }
        });

        return $body;
    }

    /**
     * What came back, as plain words cut to size, with the address and the sign-in taken out
     * before it is written. Some tools answer with a web page, whose tags nobody reading the case can use,
     * and some in an encoding other than UTF-8, whose stray bytes are replaced first.
     */
    private function kept(IntegrationConnection $connection, string $text): string
    {
        return Str::limit($connection->withoutItsSecrets(Str::squish(strip_tags(mb_scrub($text)))), self::RoomForAnAnswer);
    }

    /**
     * The body a post goes in, in the shape the connection takes at this try, so a kind
     * corrected after a refusal is sent right by "Send again". Slack's incoming webhooks take
     * `text`; a Teams Workflows address takes an Adaptive Card; any other tool gets the
     * Standard Webhooks envelope the call was saved as. Checked against Slack's and
     * Microsoft's own pages on 14 December 2026.
     *
     * @return array<string, mixed>
     */
    private function shaped(string $adapter, IntegrationAttempt $call): array
    {
        $message = $call->message;

        return match ($adapter) {
            // Slack reads these three as its own markup, and asks for them escaped.
            'slack' => ['text' => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $message)],
            'teams' => [
                'type' => 'message',
                'attachments' => [[
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'contentUrl' => null,
                    'content' => [
                        '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                        'type' => 'AdaptiveCard',
                        'version' => '1.2',
                        'body' => [['type' => 'TextBlock', 'text' => $message, 'wrap' => true]],
                    ],
                ]],
            ],
            default => $call->request_payload,
        };
    }
}
