<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\CaseEvent;
use App\Models\DocumentLink;
use App\Models\IssuedDocument;
use App\Models\LetterSetup;
use App\Models\NotificationDelivery;
use App\Models\ProcessCase;
use App\Models\User;
use App\Notifications\Sender;
use App\Notifications\TemplateCatalogue;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use finfo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The link a leaver answers the documents issued on her exit through (module 09 step 4).
 *
 * It copies a step's link (P8): no account behind it, a token kept only as a hash, alive for
 * {@see StepLink}'s 48 hours or five opens, and a fresh one always to the personal address on
 * the record, never to one typed in. It lives on a row of its own, one per email sent, rather
 * than on a step, because the exit has closed by the time it goes, and rather than on each
 * document, because one email carries one link for all of them (P13).
 *
 * Its page shows every document issued on the exit. A letter is received; the statement is
 * accepted, or refused with a reason (P9). Each answer is given once and changes nothing about
 * the exit. It goes into the exit's history, and whoever issued the document is told of a
 * refusal and of the last answer.
 *
 * A document issued after the exit has closed (step 5) is issued here too, since what it
 * needs next is this link.
 *
 * Somebody with no personal email gets no email and no link until HR presses "Go through their
 * documents with them": the same page, made at the press, sent nowhere, and naming who opened
 * it, so their answers read as given with that person (module 10.2 step 3, D2, D3).
 *
 * ponytail: the link's email is retried in the words on its row, so a retry after a fresh
 * link has gone out carries the dead one, which offers a fresh one in turn.
 */
final class DocumentLinks
{
    /** The fewest characters a refusal's reason may have, the old tool's floor (finding 7). */
    public const ReasonAtLeast = 10;

    /** The most a reason may hold, as a note on a step's link. */
    public const ReasonAtMost = 2000;

    public const SentEvent = 'documents_link_sent';

    public const AnsweredEvent = 'document_answered';

    public const IssuedEvent = 'document_issued';

    /**
     * What may be issued once the exit has closed (P15): payroll's certificate, or a letter
     * drawn again. Never the statement, whose figures were fixed when the exit closed.
     */
    public const IssuedAfterClose = [
        IssuedDocument::TaxCertificate,
        IssuedDocument::RelievingLetter,
        IssuedDocument::ExperienceLetter,
    ];

    /**
     * Send the leaver a fresh link to her documents, replacing any she holds, and hand back
     * its address. With no personal email, nothing is made or sent and nothing comes back:
     * the documents wait on the case to be gone through at HR's desk (module 10.2, D3). Any
     * link already out stops either way.
     *
     * @param  User|null  $by  whoever pressed the button on the exit's page, where a person sent it
     * @param  IssuedDocument|null  $naming  the one document the email names, where one was just issued; else every one
     * @param  User|null  $handedOverBy  whoever is opening it on their own screen, with the person at the desk ({@see self::goThroughWithThem()}), or sending it on WhatsApp
     * @param  string|null  $onWhatsAppTo  the number it is sent to on WhatsApp, by $handedOverBy ({@see self::sendOnWhatsApp()})
     */
    public function send(ProcessCase $case, ?User $by = null, ?IssuedDocument $naming = null, ?User $handedOverBy = null, ?string $onWhatsAppTo = null): ?string
    {
        return DB::transaction(function () use ($case, $by, $naming, $handedOverBy, $onWhatsAppTo): ?string {
            // The exit's own row first, as every write on it takes, so two presses in the same
            // second cannot both leave a live link.
            $locked = ProcessCase::query()->whereKey($case->getKey())->lockForUpdate()->first();

            // A cancelled onboarding has nothing left to answer (P24). The same sentence as a
            // dead link, so the page never tells the candidate before HR does.
            if ($locked?->cancelled_at !== null) {
                throw ProcessRefused::thatDocumentsLinkNoLongerOpens();
            }

            // Before anything else, so a link emailed to an address since removed never shows
            // what is issued now.
            DocumentLink::query()
                ->where('case_id', $case->getKey())
                ->whereNull('superseded_at')
                ->update(['superseded_at' => now()]);

            $reach = $case->whereToReachThem();

            if ($reach === null && $handedOverBy === null) {
                return null;
            }

            // Sent on WhatsApp, the number is where it went, and its sender is kept where whoever
            // opened it at the desk is: no new column (module 10.2 step 4).
            $address = match (true) {
                $handedOverBy === null => $reach['email'],
                $onWhatsAppTo === null => null,
                default => '+'.$onWhatsAppTo,
            };

            $token = Str::random(48);

            DocumentLink::create([
                'case_id' => $case->getKey(),
                'token' => hash('sha256', $token),
                'sent_to' => $address,
                'filled_in_by' => $handedOverBy?->getKey(),
                'expires_at' => now()->addHours(StepLink::LastsHours),
            ]);

            // Her page lists every one either way: every one the link answers, which on an
            // onboarding leaves out the offers, answered on their own step (module 10 step 4).
            $documents = $naming === null ? $case->documentsOnTheirLink()->get() : collect([$naming]);

            // Where it went is in full, as for a step's link: the record a tribunal reads. One
            // opened at HR's desk names whoever opened it, as the actor as well, and one sent on
            // WhatsApp whoever opened WhatsApp to send it, never that it arrived (P5).
            CaseEvent::create([
                'case_id' => $case->getKey(),
                'actor_id' => ($by ?? $handedOverBy)?->getKey(),
                'type' => self::SentEvent,
                'payload' => array_filter([
                    'documents' => $documents->pluck('kind')->all(),
                    'sent_to' => $address,
                    ($onWhatsAppTo === null ? 'filled_in_by' : 'sent_on_whatsapp_by') => $handedOverBy?->name,
                ], fn (mixed $value): bool => $value !== null),
            ]);

            $opensAt = $case->tenant->addressFor('/documents/'.$token);

            if ($handedOverBy !== null) {
                return $opensAt;
            }

            (new Sender)->sendOurOwnWords(
                $case,
                TemplateCatalogue::LinkToTheirDocuments,
                $case->subject ?? $reach,
                $case->tenant->name.' — your documents',
                self::invitation($case, $reach['name'], $documents, $opensAt, 'it will offer you a new one'),
                null,
                $by,
            );

            return $opensAt;
        });
    }

    /**
     * Make a link to their documents and hand its address to HR to open on their own screen,
     * with the person at the desk, when there is no personal email to send it to (module 10.2,
     * D2). Nothing is sent. Pressing again replaces it, as a fresh link does.
     */
    public function goThroughWithThem(ProcessCase $case, User $by): string
    {
        if (! $this->mayGoThroughWithThem($case, $by)) {
            throw ProcessRefused::notDocumentsYouMayGoThrough($case->personName() ?? 'the person this case is about');
        }

        return (string) $this->send($case, handedOverBy: $by);
    }

    /**
     * Make a link to their documents and hand back WhatsApp's click-to-chat address with it
     * written into a message to their phone, for HR to send from their own device (module 10.2,
     * P5, step 4's D1). The product sends nothing. Pressed by whoever may go through them at the
     * desk, since the link lands in the presser's own WhatsApp, and stopping any live link, as
     * pressing that does.
     */
    public function sendOnWhatsApp(ProcessCase $case, User $by): string
    {
        $about = $case->personName() ?? 'the person this case is about';

        if (! $this->mayGoThroughWithThem($case, $by)) {
            throw ProcessRefused::notDocumentsYouMayGoThrough($about);
        }

        $number = $case->whatsAppNumber() ?? throw ProcessRefused::noNumberWhatsAppCanOpen($about);

        $opensAt = (string) $this->send($case, handedOverBy: $by, onWhatsAppTo: $number);

        // Naming only what still waits: a letter issued again sits beside the first, and both
        // named would read as a mistake (step 4's walk).
        $waiting = $case->documentsOnTheirLink()->get()->filter(fn (IssuedDocument $document): bool => $document->waitsOnTheirLink());

        return StepLink::onWhatsApp($number, self::invitation(
            $case, $about, $waiting, $opensAt, 'ask HR at '.$case->tenant->name.' for a new one',
        ));
    }

    /**
     * The words around a documents link, emailed or written into WhatsApp, ending with what to
     * do once it stops working.
     *
     * @param  Collection<int, IssuedDocument>  $documents
     */
    private static function invitation(ProcessCase $case, string $name, Collection $documents, string $opensAt, string $once): string
    {
        return $name.",\n\n"
            .$case->tenant->name.' has issued your '
            .$documents->map(fn (IssuedDocument $document): string => strtolower($document->name()))->join(', ', ' and ')
            .". Open this link to read, download and answer each one:\n\n"
            .$opensAt."\n\n"
            .($documents->contains('kind', IssuedDocument::SettlementStatement) ? "You can accept the settlement statement, or refuse it and say why.\n\n" : '')
            .'The link works for the next '.StepLink::LastsHours.' hours and can be opened '
            .StepLink::Opens.' times. If it stops working, '.$once.".\n";
    }

    /**
     * Whether this person may open their documents with them at the desk, asked by the case
     * page's button and by the press alike: no personal email, a document still waiting, a case
     * they may fill in with them, and every document the page shows one they may open on the
     * case page, since whoever sits with them sees the lot (D2).
     */
    public function mayGoThroughWithThem(ProcessCase $case, User $by): bool
    {
        $documents = $case->documentsOnTheirLink()->get();

        return $case->cancelled_at === null
            && $case->whereToReachThem() === null
            && $documents->contains(fn (IssuedDocument $document): bool => $document->waitsOnTheirLink())
            && $by->can('fillInWithThem', $case)
            && $documents->every(fn (IssuedDocument $document): bool => $by->can($document->openedBy(), $case));
    }

    /**
     * Send a fresh link from the exit's page, while a document waits for an answer: for a
     * leaver whose first email never arrived, such as to an address since corrected (P14).
     *
     * Once a day for each exit, as a chase is, so the button cannot be used to fill the
     * leaver's inbox. A press whose email is still being tried counts; one given up on does
     * not.
     *
     * ponytail: two presses in the same instant both find none sent today and both send, as
     * for the chase button. The button is disabled while its request runs; take the exit's
     * lock before the check if that ever proves not enough.
     */
    public function sendByHand(ProcessCase $case, User $by): void
    {
        $about = $case->personName() ?? 'the person this case is about';

        // Only what the link answers: an offer waits on its own step (module 10 step 3).
        if (! $case->issuedDocuments()->get()->contains(fn (IssuedDocument $document): bool => $document->waitsOnTheirLink())) {
            throw ProcessRefused::everyDocumentIsAnswered($about);
        }

        if ($case->whereToReachThem() === null) {
            throw ProcessRefused::thereIsNowhereToSendTheirDocuments($about);
        }

        // Laravel writes a time into a query exactly as it reads, so the client's midnight
        // goes in as UTC rather than as a wall-clock time UTC would misread.
        $startOfToday = CarbonImmutable::now($case->tenant->timezone)->startOfDay()->utc();

        $sentToday = NotificationDelivery::query()
            ->where('case_id', $case->getKey())
            ->where('template_key', TemplateCatalogue::LinkToTheirDocuments)
            ->whereNotNull('triggered_by')
            ->where('status', '!=', NotificationDelivery::Undelivered)
            ->where('created_at', '>=', $startOfToday)
            ->exists();

        if ($sentToday) {
            throw ProcessRefused::aFreshLinkAlreadyWentToday($about);
        }

        $this->send($case, $by);
    }

    /**
     * Issue one document on an exit that has closed (step 5): payroll's certificate stored
     * exactly as uploaded, or a letter drawn again from the company's wording as it is now,
     * beside the first. No step and no reopen. Then a fresh link naming only it (P18).
     *
     * Recorded in the issuer's name, as an event the exit's list of changes does not read
     * (P20). The link is sent with nobody's name on it, so it is not a chase and leaves HR's
     * once-a-day fresh link alone.
     *
     * @param  string|null  $upload  the certificate's bytes as uploaded
     */
    public function issueAfterClose(ProcessCase $case, string $kind, ?string $upload, User $by): IssuedDocument
    {
        $about = $case->subject?->name ?? 'the person this case is about';

        if (! self::theyLeftBy($case)) {
            throw ProcessRefused::onlyOnceTheyHaveLeft($about);
        }

        if (! in_array($kind, self::IssuedAfterClose, true)
            || $by->cannot('issueAfterClose', $case)
            || $by->cannot(IssuedDocument::openedByOf($kind), $case)) {
            throw ProcessRefused::notADocumentYouMayIssue($about);
        }

        // Read from the bytes, never the name, as every file this product takes is.
        if ($kind === IssuedDocument::TaxCertificate
            && (strlen((string) $upload) > StepForm::DocumentKilobytes * 1024
                || (new finfo(FILEINFO_MIME_TYPE))->buffer((string) $upload) !== 'application/pdf')) {
            throw ProcessRefused::theCertificateIsNotAPdf(intdiv(StepForm::DocumentKilobytes, 1024));
        }

        $document = DB::transaction(function () use ($case, $kind, $upload, $by): IssuedDocument {
            // The exit's own row first, as every write on it takes, so an answer given in the
            // same instant counts this document as still waiting.
            ProcessCase::query()->whereKey($case->getKey())->lockForUpdate()->first();

            $letter = new Letter;

            // The letters' pictures read only for a letter, so one that cannot be read never
            // stops a certificate.
            $document = $kind === IssuedDocument::TaxCertificate
                ? $letter->store($case, $kind, (string) $upload, $by)
                : $letter->issue($case, $kind, $letter->page(
                    $letter->tokensFor($case),
                    LetterSetup::current()->wordingOf($kind),
                    LetterSetup::current()->around(),
                ), $by);

            CaseEvent::create([
                'case_id' => $case->getKey(),
                'actor_id' => $by->getKey(),
                'type' => self::IssuedEvent,
                'payload' => ['document' => $kind, 'issued_document_id' => $document->getKey()],
            ]);

            return $document;
        });

        $this->send($case, naming: $document);

        return $document;
    }

    /**
     * Whether the leaver has left by this exit, so it may take a document after closing:
     * closed, its last working day come, and not turned down by somebody at the company,
     * whose letters would go to a person still working there. One the leaver turned down from
     * their own link still counts, as it does for switching off their sign-in
     * ({@see CaseEngine::exitsThatMayOweASwitchOff()}), but only from that day, as the letters
     * step is (P12): a final letter is never given before it (finding 24).
     */
    public static function theyLeftBy(ProcessCase $case): bool
    {
        return $case->state === ProcessCase::Closed
            && $case->lastWorkingDayStillAhead() === null
            && $case->events()
                ->where('type', 'case_closed')
                ->where('payload->because', 'rejected')
                ->whereNotNull('actor_id')
                ->doesntExist();
    }

    /**
     * Send another link for the same exit, to the address on the record, asked for by whoever
     * holds this one. Only the live link may ask, as for a step's link: an older copy asking
     * again would replace the leaver's working link as often as it liked. With no address on
     * the record, a new page is HR's to open at the desk (D2).
     */
    public function sendAgain(DocumentLink $link): void
    {
        if ($link->superseded_at !== null) {
            throw ProcessRefused::aNewerDocumentsLinkHasGoneOut();
        }

        if ($link->case->whereToReachThem() === null) {
            throw ProcessRefused::thatDocumentsLinkNoLongerOpensAskHr($link->case->tenant->name);
        }

        $this->send($link->case);
    }

    /**
     * The row a token opens, whatever state it is in, so the person holding a dead one is
     * offered a fresh one. Inside the client company's wall, so a token opens only at the
     * address it was sent for; on the platform's own address it opens nothing.
     */
    public function find(string $token): ?DocumentLink
    {
        if (TenantContext::id() === null) {
            return null;
        }

        return DocumentLink::query()->where('token', hash('sha256', $token))->first();
    }

    /**
     * Whether this link still works, in one place for its page, its files and its answers.
     *
     * The opens count only stops the page opening again. A document opened or answered from a
     * page already open costs nothing, so the fifth open can still be answered from. A
     * cancelled onboarding's link is dead too (module 10 step 6, P24).
     */
    public function refuseUnlessItStillWorks(DocumentLink $link, bool $toOpenThePage = false): void
    {
        $dead = $link->superseded_at !== null
            || $link->expires_at->isPast()
            || ($toOpenThePage && $link->opens >= StepLink::Opens)
            || $link->case->cancelled_at !== null;

        if ($dead) {
            throw ProcessRefused::thatDocumentsLinkNoLongerOpens();
        }
    }

    /** Count one opening of the page. */
    public function opened(DocumentLink $link): void
    {
        $link->increment('opens');
    }

    /**
     * Record the leaver's answer to one document, once.
     *
     * Checked again under the exit's lock, so a fresh link sent a moment ago, or the same
     * answer pressed twice, is refused rather than written. The database refuses a second
     * answer and any answer the document's kind does not take on its own as well.
     */
    public function answer(DocumentLink $link, IssuedDocument $document, string $answer, ?string $reason): IssuedDocument
    {
        return DB::transaction(function () use ($link, $document, $answer, $reason): IssuedDocument {
            ProcessCase::query()->whereKey($link->case_id)->lockForUpdate()->first();

            $link->refresh();
            $this->refuseUnlessItStillWorks($link);

            // Single-purpose: a link answers only the documents of its own exit.
            if ((int) $document->case_id !== (int) $link->case_id) {
                throw ProcessRefused::thatDocumentsLinkNoLongerOpens();
            }

            $document->refresh();
            $case = $link->case;
            $name = strtolower($document->name());

            if ($document->answer !== null) {
                throw ProcessRefused::thatDocumentIsAlreadyAnswered($name, lcfirst((string) $document->answerReads($case->tenant->timezone)));
            }

            if (! in_array($answer, $document->answersOffered(), true)) {
                throw ProcessRefused::notAnAnswerThatDocumentTakes($name);
            }

            $reason = $answer === 'refused' ? trim((string) $reason) : null;

            if ($reason !== null && mb_strlen($reason) < self::ReasonAtLeast) {
                throw ProcessRefused::aRefusalNeedsAReason($name, self::ReasonAtLeast);
            }

            if ($reason !== null && mb_strlen($reason) > self::ReasonAtMost) {
                throw ProcessRefused::thatReasonIsTooLong(self::ReasonAtMost);
            }

            $document->forceFill(['answer' => $answer, 'reason' => $reason, 'answered_at' => now()])->save();

            // A candidate has no account until the onboarding's last step (module 10 step 4).
            $about = (string) $case->personName();

            // Against the address, never a user, as an answer through a step's link is.
            CaseEvent::create([
                'case_id' => $case->getKey(),
                'actor_id' => null,
                'type' => self::AnsweredEvent,
                'payload' => array_filter([
                    'document' => $document->kind,
                    'issued_document_id' => $document->getKey(),
                    'answer' => $answer,
                    'reason' => $reason,
                    // Opened at the desk, it names who with; sent on WhatsApp, the number and
                    // who sent it, since they answered alone (module 10.2 step 4, D3).
                    'answered_by' => [
                        'name' => $about,
                        ...match (true) {
                            $link->filledInBy === null => ['email' => $link->sent_to],
                            $link->sent_to === null => ['email' => null, 'filled_in_by' => $link->filledInBy->name],
                            default => ['phone' => $link->sent_to, 'sent_on_whatsapp_by' => $link->filledInBy->name],
                        },
                    ],
                ], fn (mixed $value): bool => $value !== null),
            ]);

            $this->tellWhoeverIssuedIt($case, $document, $about);

            return $document;
        });
    }

    /**
     * Tell whoever issued the document of the last answer, which names every one they may
     * open, or else of a refusal: one email, never both for one press. Not whoever raised the
     * exit, who can be the leaver herself. Sent once the answer is saved, never from inside
     * the write.
     */
    private function tellWhoeverIssuedIt(ProcessCase $case, IssuedDocument $document, string $about): void
    {
        $issuer = $document->issuedBy;
        $every = $case->documentsOnTheirLink()->get();
        $timezone = $issuer->timezone ?? $case->tenant->timezone;

        if ($every->every(fn (IssuedDocument $each): bool => $each->answer !== null)) {
            // Only what they may open: since step 5 a letter can be issued again by somebody
            // who may not see the statement or the tax certificate.
            $theyMayOpen = $every->filter(fn (IssuedDocument $each): bool => $issuer->can($each->openedBy(), $case));

            // None at all, such as after they left HR, is nothing to tell them.
            if ($theyMayOpen->isEmpty()) {
                return;
            }

            DB::afterCommit(fn (): mixed => (new Sender)->send($case, TemplateCatalogue::DocumentsAnsweredIssuer, $issuer, [
                'document.answered_by' => $about,
                'documents.answers' => $theyMayOpen
                    ->map(fn (IssuedDocument $each): string => $each->name().': '.lcfirst((string) $each->answerReads($timezone))
                        .($each->reason === null ? '' : '. The reason given was: '.$each->reason))
                    ->join("\n"),
            ]));

            return;
        }

        if ($document->answer === 'refused') {
            DB::afterCommit(fn (): mixed => (new Sender)->send($case, TemplateCatalogue::DocumentRefusedIssuer, $issuer, [
                'document.name' => strtolower($document->name()),
                'document.answered_by' => $about,
                'document.reason' => (string) $document->reason,
            ]));
        }
    }
}
