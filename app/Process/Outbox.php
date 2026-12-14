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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The calls a case owes a company's other tools (module 11): saved in the same write as the
 * answer that owes them, and sent by the every-minute pass. The industry calls it the outbox.
 *
 * **Saved with the answer, sent later.** A call exists if and only if the answer does, and the
 * answer never waits on somebody else's server: a failed call is shown on the case and never
 * holds the step. At step 1 the one action is a post, written in a step's opening or
 * completing actions as `{"action": "webhook.post", "connection": "hr-channel", "message": "…"}`.
 *
 * **Tried as a message is**: 15 seconds to answer, then again after 5, 30 and 120 minutes, and
 * given up with "Send again" on the case. Every failure is tried again, timeouts included,
 * except "410 Gone", which the Standard Webhooks specification says means stop. The same key
 * goes in the `webhook-id` header on every try, so a tool that checks it drops the repeat.
 */
final class Outbox
{
    public const Post = 'webhook.post';

    /** Seconds a tool has to answer one call. */
    private const SecondsToAnswer = 15;

    /** How much of what a tool answered is worth keeping. */
    private const RoomForAnAnswer = 500;

    /**
     * Save a post owed by a step that has just opened, or just been finished, as its actions
     * say. Called inside the write that opens or finishes it.
     *
     * A connection the company has not set up yet is passed over: the action waits on its
     * steps until somebody pastes the address. Words that come out empty are passed over with a
     * line in the log, as a message with no wording is. Neither is a reason to fail the answer
     * somebody just gave.
     *
     * @param  bool  $opened  true as the step opens, false as it is finished
     */
    public function owe(ProcessCase $case, ProcessStep $step, bool $opened): void
    {
        $actions = (array) ($opened ? $step->on_open : $step->on_complete);

        foreach ($actions as $action) {
            if (($action['action'] ?? null) !== self::Post) {
                continue;
            }

            $connection = IntegrationConnection::query()->where('key', (string) ($action['connection'] ?? ''))->first();

            if (! $connection instanceof IntegrationConnection) {
                continue;
            }

            $message = trim(Wording::filledIn((string) ($action['message'] ?? ''), [
                ...(new Sender)->factsAbout($case, $connection->name, null),
                'step.name' => $step->name,
                'case.last_working_day' => $case->statutory_from?->format('j F Y') ?? '',
            ]));

            if ($message === '') {
                Log::warning('A post came out with no words in it and was not owed.', [
                    'case' => $case->getKey(),
                    'step' => $step->sequence,
                ]);

                continue;
            }

            (new IntegrationAttempt)->forceFill([
                'case_id' => $case->getKey(),
                'step_sequence' => $step->sequence,
                'connection_id' => $connection->getKey(),
                'idempotency_key' => (string) Str::uuid(),
                'message' => $message,
                'request_payload' => [
                    'type' => $opened ? 'step.opened' : 'step.completed',
                    'timestamp' => now()->toIso8601String(),
                    'data' => [
                        'case' => '#'.$case->number,
                        'step' => $step->name,
                        'text' => $message,
                    ],
                ],
                'status' => IntegrationAttempt::Waiting,
            ])->save();
        }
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
     * Put every call on this case that was given up on back in line, for the next pass, as
     * sent the first time: the same words and the same key, to the address the connection has
     * now. "Send again" on the case, once the address is mended.
     *
     * @return int how many were put back
     */
    public function sendAgain(ProcessCase $case): int
    {
        return IntegrationAttempt::query()
            ->where('case_id', $case->getKey())
            ->where('status', IntegrationAttempt::Undelivered)
            ->update(['status' => IntegrationAttempt::Waiting, 'attempt_no' => 0, 'updated_at' => now()]);
    }

    /**
     * Make one try, and say on the row how it went. Nothing escapes: a tool that is down must
     * not stop the rest of the pass, and the row is what says so.
     */
    private function send(IntegrationAttempt $call): IntegrationAttempt
    {
        $connection = $call->connection;
        $call->attempt_no++;
        $call->attempted_at = now();

        try {
            $host = (string) parse_url($connection->address, PHP_URL_HOST);
            $port = parse_url($connection->address, PHP_URL_PORT) ?? 443;
            $ip = IntegrationConnection::publicIpOf($connection->address);

            $response = Http::timeout(self::SecondsToAnswer)
                ->connectTimeout(self::SecondsToAnswer)
                // A redirect would be a second address nobody checked.
                ->withoutRedirecting()
                // To the IP just checked, not to a second lookup of the name.
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]])
                ->withHeaders(['webhook-id' => $call->idempotency_key])
                ->post($connection->address, $this->shaped($connection->adapter, $call));

            $call->http_status = $response->status();
            $call->response_body = $this->kept($connection, $response->body());
            $call->status = match (true) {
                $response->successful() => IntegrationAttempt::Sent,
                $response->status() === 410 => IntegrationAttempt::Undelivered,
                default => IntegrationAttempt::Failed,
            };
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
     * What came back, as plain words cut to size, with the address taken out before it is
     * written. Some tools answer with a web page, whose tags nobody reading the case can use,
     * and some in an encoding other than UTF-8, whose stray bytes are replaced first.
     */
    private function kept(IntegrationConnection $connection, string $text): string
    {
        return Str::limit($connection->withoutTheAddress(Str::squish(strip_tags(mb_scrub($text)))), self::RoomForAnAnswer);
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
