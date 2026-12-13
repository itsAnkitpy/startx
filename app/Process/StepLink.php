<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\CaseEvent;
use App\Models\CaseStep;
use App\Models\IssuedDocument;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\User;
use App\Notifications\Sender;
use App\Notifications\TemplateCatalogue;
use App\Policies\ProcessCasePolicy;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The link that lets somebody with no account answer one step, once.
 *
 * A step marked `external` has no resolved set at all — that is the point of it rather
 * than a gap in it. Permission to act is this link and nothing else, checked on the
 * server every time it is opened and again when an answer is submitted, so an employee
 * who obtains the link is refused in exactly the same words as a stranger.
 *
 * **The link is capped by time and by how many times it is opened, and it can always be
 * asked for again.** DocuSign expires an unauthenticated recipient's link after five
 * clicks or forty-eight hours, and the complaint in their own community is never the cap
 * — it is having no way to get another one. A cap with no way back is a support ticket
 * dressed as a security control, so the person holding a dead link is offered a fresh one
 * to **the address already on the record** and never to an address they type.
 *
 * **The token is opaque and checked against the database rather than signed.** Laravel's
 * signed URLs carry an expiry inside the address and verify without storing anything,
 * which is genuinely less code — but they cannot count opens, cannot be withdrawn, and
 * cannot be re-issued, and all three are required here. Keeping the expiry in the row
 * beside the count means one answer to "does this still work" instead of two that can
 * disagree. What is stored is a hash of the token, so the database never holds anything
 * that would open a step if it leaked.
 *
 * **The row it lives on is the step's own attempt row.** A link is not a separate thing
 * to be reconciled with the step later: issuing one is the moment somebody first touches
 * the step, which is exactly when `case_steps` grows a row, and the same one-live-attempt
 * rule that stops two colleagues claiming a shared step stops a step having two live
 * links. Re-issuing marks the old row replaced and puts the new one behind it, which is
 * the send-back's order and the only one that rule allows — so every link ever sent stays
 * readable and nothing is overwritten.
 *
 * ponytail: the message is a plain line of text sent through Laravel's mailer. Module 06
 * owns letters, templates and the delivery log that records what was actually sent;
 * replace this with its sender when that arrives, and the record of who was asked is
 * already here in the case's own history.
 */
final class StepLink
{
    /**
     * How long a link works for, and how many times it may be opened. Both are DocuSign's
     * shipped numbers rather than invented ones. Constants rather than client settings
     * until a client asks for their own; module 12's screens are where that would live.
     */
    public const LastsHours = 48;

    public const Opens = 5;

    /** What the case's own record calls a link going out. */
    public const IssuedEvent = 'link_issued';

    private AvailableSteps $reader;

    private AssigneeResolver $assignees;

    public function __construct()
    {
        $this->reader = new AvailableSteps;
        $this->assignees = new AssigneeResolver;
    }

    /**
     * Send a fresh link for a step, and hand back the address it points at.
     *
     * Only for a step it is actually somebody's turn to answer, read through the same
     * reader every other door uses: a link for a step three groups away would sit in an
     * inbox working on nothing, and would put a row on a step nobody has reached.
     *
     * Any live link for the step is marked replaced first, so asking again never leaves
     * two working links for one answer.
     *
     * @param  User|null  $chasedBy  whoever pressed the chase button on the case, where that is what sent it
     * @param  User|null  $handedOverBy  whoever is opening it on their own screen, with the person at the desk ({@see self::fillInWithThem()}), or sending it on WhatsApp
     * @param  string|null  $onWhatsAppTo  the number it is sent to on WhatsApp, by $handedOverBy ({@see self::sendOnWhatsApp()})
     */
    public function issue(ProcessCase $case, int $sequence, ?User $chasedBy = null, ?User $handedOverBy = null, ?string $onWhatsAppTo = null): string
    {
        return DB::transaction(function () use ($case, $sequence, $chasedBy, $handedOverBy, $onWhatsAppTo): string {
            // The case's own row for the rest of this, and its live rows read again
            // behind it — the same order every other write in the engine takes. Two
            // people pressing "send me a new link" in the same second would otherwise
            // both replace the same attempt and both insert behind it, and the database's
            // one-live-attempt rule would turn the loser into a server error on a page
            // somebody outside the company is looking at.
            ProcessCase::query()->whereKey($case->getKey())->lockForUpdate()->first();
            $case->unsetRelation('liveSteps');

            $available = $this->reader->for($case)->first(
                fn (AvailableStep $step) => $step->step->sequence === $sequence
            ) ?? throw ProcessRefused::itIsNotThatStepsTurn($sequence);

            $step = $available->step;

            if (! $this->assignees->isForSomebodyWithNoAccount($step)) {
                throw ProcessRefused::thatStepIsNotAnsweredByALink($step->name);
            }

            $person = $handedOverBy === null
                ? $this->whoAnswersIt($case, $step->name)
                : ['name' => (string) $case->personName(), 'email' => null];
            $token = Str::random(48);

            // Sent on WhatsApp, it names who sent it and the number, never "filled in with": they
            // answer alone, on their own phone (module 10.2 step 4, D3).
            $handedOver = match (true) {
                $handedOverBy === null => [],
                $onWhatsAppTo === null => ['filled_in_by' => $handedOverBy->name],
                default => ['sent_on_whatsapp_by' => $handedOverBy->name, 'phone' => '+'.$onWhatsAppTo],
            };

            $available->attempt?->forceFill(['superseded_at' => now()])->save();

            CaseStep::create([
                'case_id' => $case->getKey(),
                'sequence' => $sequence,
                'external_assignee' => array_filter([
                    'name' => $person['name'],
                    'email' => $person['email'],
                    'token' => hash('sha256', $token),
                    'expires_at' => CarbonImmutable::now()->addHours(self::LastsHours)->toIso8601String(),
                    'opens' => 0,
                    ...$handedOver,
                ], fn (mixed $value) => $value !== null),
            ]);

            $address = $this->addressFor($case, $token);

            // Named in the case's own history, because "who was asked" has to be
            // answerable a year later and the link itself is gone by then. The address is
            // written in full: this is the record a tribunal reads, and a masked address
            // there proves nothing about who was asked. One opened at HR's desk has no
            // address, and names whoever opened it, as the actor as well. One sent on WhatsApp
            // names the number: that HR opened WhatsApp to send it, never that it arrived (P5).
            CaseEvent::create([
                'case_id' => $case->getKey(),
                'actor_id' => $handedOverBy?->getKey(),
                'type' => self::IssuedEvent,
                'payload' => array_filter([
                    'step' => $step->name,
                    'sequence' => $sequence,
                    'sent_to' => $person['email'],
                    ...$handedOver,
                ], fn (mixed $value) => $value !== null),
            ]);

            if ($handedOverBy !== null) {
                return $address;
            }

            // Through the one thing that sends a message and writes down that it did, so
            // this shows on the case's own list of what was sent beside every other
            // message — with no account behind it, which is what the leaver reading it has
            // and what that list has to be able to show. The words stay here rather than
            // in the catalogue a client rewords: this is the only message whose body has
            // to carry a working link, and the wording screen cannot yet insist a client
            // keeps a token in a sentence they have rewritten.
            //
            // Addressed to the person rather than to the bare address, so the list names
            // them: the leaver answering through a link still has a record here, and is
            // often somebody who signs in every day for everything else.
            (new Sender)->sendOurOwnWords(
                $case,
                TemplateCatalogue::LinkToAnswerAStep,
                $case->subject ?? $person,
                $case->tenant->name.' — '.$step->nameForTheirLink(),
                $this->invitation($case, $step, $person['name'], $address, 'it will offer you a new one'),
                $sequence,
                $chasedBy,
            );

            return $address;
        });
    }

    /**
     * Make a link for this step and hand its address to HR to open on their own screen, with
     * the person at the desk, when there is no email to send it to (module 10.2, P4). Nothing
     * is sent. Made at the press, because only a scrambled copy of any link is kept, so one
     * made earlier could never be opened (D1). Pressing again replaces it, as asking again does.
     */
    public function fillInWithThem(ProcessCase $case, int $sequence, User $by): string
    {
        $step = $case->template->steps->firstWhere('sequence', $sequence);

        if ($step === null || ! $this->mayFillIn($case, $step, $by)) {
            throw ProcessRefused::notOneYouMayFillIn($step?->name ?? 'that step');
        }

        return $this->issue($case, $sequence, handedOverBy: $by);
    }

    /**
     * Make a link for this step and hand back WhatsApp's click-to-chat address with it written
     * into a message to their phone, for HR to send from their own device (module 10.2, P5). The
     * product sends nothing. Pressed by whoever may fill it in with them at the desk, since the
     * link lands in the presser's own WhatsApp (step 2's security review), and replacing any
     * live link, as pressing that does.
     */
    public function sendOnWhatsApp(ProcessCase $case, int $sequence, User $by): string
    {
        $step = $case->template->steps->firstWhere('sequence', $sequence);

        if ($step === null || ! $this->mayFillIn($case, $step, $by)) {
            throw ProcessRefused::notOneYouMayFillIn($step?->name ?? 'that step');
        }

        $number = $case->whatsAppNumber() ?? throw ProcessRefused::noNumberWhatsAppCanOpen((string) $case->personName());

        $address = $this->issue($case, $sequence, handedOverBy: $by, onWhatsAppTo: $number);

        return self::onWhatsApp($number, $this->invitation(
            $case, $step, (string) $case->personName(), $address, 'ask HR at '.$case->tenant->name.' for a new one',
        ));
    }

    /** WhatsApp's click-to-chat address, with the message written in (finding 5). */
    public static function onWhatsApp(string $number, string $message): string
    {
        return 'https://wa.me/'.$number.'?text='.rawurlencode($message);
    }

    /**
     * Whether this person may open this step with the person at their desk, asked by the case
     * page's button and by the press alike: a step waiting to be filled in, on a case they may
     * fill in with them ({@see ProcessCasePolicy::fillInWithThem()}). A step that answers a
     * document shows it on its page, so it also needs the case page's own right to open that
     * document: the offer carries the pay, which the request's raiser may not see (module 10.2
     * step 2, security review).
     */
    public function mayFillIn(ProcessCase $case, ProcessStep $step, User $by): bool
    {
        $kind = $step->answers();

        return $this->waitsToBeFilledIn($case, $step)
            && $by->can('fillInWithThem', $case)
            && ($kind === null || $by->can(IssuedDocument::openedByOf($kind), $case));
    }

    /**
     * Whether this step, once it is somebody's turn, is filled in with the person at HR's desk
     * rather than sent: their own step, a candidate's or a leaver's, and no email to send it to
     * (module 10.2, step 2 and step 3's D1). Never on a case about nobody, which has nobody to
     * sit with.
     */
    public function waitsToBeFilledIn(ProcessCase $case, ProcessStep $step): bool
    {
        return $case->template->subject_kind !== 'none'
            && $this->assignees->isForSomebodyWithNoAccount($step)
            && $case->whereToReachThem() === null;
    }

    /**
     * The row a token opens, whatever state it is in.
     *
     * Replaced and used links are found too rather than filtered out, so the person
     * holding one is told to ask for another instead of being told their link never
     * existed. Scoped to the client company by the wall every query carries, so a token
     * only ever opens a step at the address it was sent for.
     */
    public function find(string $token): ?CaseStep
    {
        // A link opened on the platform's own address rather than the company's has no
        // company in scope, and the wall refuses every read outright rather than answering
        // with nothing. That is right everywhere else and would be a server error here, so
        // it is answered as a token that opens nothing — which is what it is.
        if (TenantContext::id() === null) {
            return null;
        }

        return CaseStep::query()
            ->where('external_assignee->token', hash('sha256', $token))
            ->latest('id')
            ->first();
    }

    /**
     * The step this link can still answer, or a refusal.
     *
     * Read through the same reader every other door in the product reads through, so a
     * case that was cancelled or answered by some other route closes this link too rather
     * than showing a form that would be refused on submission.
     */
    public function stepItAnswers(CaseStep $link, bool $toOpenThePage = false): AvailableStep
    {
        $this->refuseUnlessItStillWorks($link, $toOpenThePage);

        return $this->reader->for($link->case)->first(
            fn (AvailableStep $waiting) => $waiting->step->sequence === (int) $link->sequence
        ) ?? throw ProcessRefused::thatLinkNoLongerOpens();
    }

    /**
     * Whether this link still opens anything, in one place so that opening it and
     * answering through it can never disagree.
     *
     * The opens count only stops the page opening again, as on {@see DocumentLinks}, so the
     * fifth open can still be answered from.
     *
     * All four failures say the same sentence. A different one for each would tell
     * somebody working through guessed addresses which guesses were nearly right, and to
     * the person holding a real link they all mean the same thing anyway.
     */
    public function refuseUnlessItStillWorks(CaseStep $link, bool $toOpenThePage = false): void
    {
        $held = (array) $link->external_assignee;

        $dead = $link->superseded_at !== null
            || $link->acted_at !== null
            || ($held['used_at'] ?? null) !== null
            || ($toOpenThePage && (int) ($held['opens'] ?? 0) >= self::Opens)
            || CarbonImmutable::parse($held['expires_at'] ?? null)->isPast();

        if ($dead) {
            throw ProcessRefused::thatLinkNoLongerOpens();
        }
    }

    /**
     * Count one opening of the link.
     *
     * Counted when the page is drawn rather than when an answer is sent, which is what a
     * click cap means everywhere it ships. It costs the recipient an open every time they
     * look at the step without answering, and that is the trade the cap is: five looks is
     * generous for one question, and the way back is a new link rather than a bigger
     * number.
     */
    public function opened(CaseStep $link): void
    {
        $held = (array) $link->external_assignee;
        $held['opens'] = (int) ($held['opens'] ?? 0) + 1;

        $link->external_assignee = $held;
        $link->save();
    }

    /**
     * Send another link for whatever step this one was for, to the address on the record.
     *
     * **The address is never taken from the request.** Somebody holding a dead link may
     * ask for a new one and that is all they may do: choosing where it goes would turn a
     * finished link into a way of having the next one delivered somewhere else.
     */
    public function issueAgain(CaseStep $link): string
    {
        // Only the link that is still the live one, which is always the link the person
        // it belongs to is holding. Every older link is somebody else's copy — forwarded,
        // sitting in an archive, or read out of a mailbox — and letting one of those ask
        // again would let whoever holds it replace the recipient's working link over and
        // over, so the person the step is actually waiting on could never answer it, and
        // every attempt would put another message in their personal inbox.
        if ($link->superseded_at !== null) {
            throw ProcessRefused::aNewerLinkHasAlreadyGoneOut();
        }

        return $this->issue($link->case, (int) $link->sequence);
    }

    /**
     * Who answers this step, and where to reach them: the person the case is about at
     * their personal address, the only one that outlives the account, or a candidate at
     * the case's latest answer ({@see ProcessCase::whereToReachThem()}).
     *
     * @return array{name: string, email: string}
     */
    private function whoAnswersIt(ProcessCase $case, string $step): array
    {
        return $case->whereToReachThem() ?? throw ProcessRefused::thereIsNowhereToSendTheLink(
            $step,
            $case->subject?->name ?? $case->candidateName() ?? 'the person this case is about',
        );
    }

    /**
     * The words around a step's link, emailed or written into WhatsApp, ending with what to do
     * once it stops working.
     */
    private function invitation(ProcessCase $case, ProcessStep $step, string $name, string $address, string $once): string
    {
        return $name.",\n\n"
            .($step->answers() === null
                ? $case->tenant->name.' needs you to answer one step: '.$step->name.".\n\n"
                : $case->tenant->name.' has sent you your '.strtolower(IssuedDocument::nameOf($step->answers()))
                    .(in_array('sent_back', (array) $step->allowed_outcomes, true) ? ' to accept or decline' : ' to accept')
                    .".\n\n")
            .$address."\n\n"
            .'The link works for the next '.self::LastsHours.' hours and can be opened '
            .self::Opens.' times. If it stops working, '.$once.".\n";
    }

    /** The client company's own address with the token on it. */
    private function addressFor(ProcessCase $case, string $token): string
    {
        return $case->tenant->addressFor('/step/'.$token);
    }
}
