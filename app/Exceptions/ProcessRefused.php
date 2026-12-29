<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Every refusal the process engine makes, one named constructor each — the same shape
 * module 01 uses for the employee record, the reference lists and the settings store.
 *
 * One class rather than six, because from a caller's point of view these are all the
 * same event: the engine would not accept what it was given, and the message says why
 * in words a client could be shown.
 */
class ProcessRefused extends RuntimeException
{
    /**
     * The process is not fit to go live, with every problem named at once rather than
     * the first one found.
     *
     * All of them together on purpose: Anjali fixing one, republishing, and being told
     * about the next is six round trips through a screen she is using for the first
     * time. The same choice the flat-file importer makes when it reports every rejected
     * row instead of stopping at the first.
     *
     * @param  list<string>  $problems
     */
    public static function cannotPublish(string $name, int $version, array $problems): self
    {
        $listed = implode("\n  - ", $problems);

        return new self(
            "[{$name}] version {$version} cannot go live yet:\n  - {$listed}"
        );
    }

    /*
    | Reading a process out of a flat file
    */

    /**
     * The file is not a process, with every bad row named at once and nothing written.
     *
     * Nothing at all rather than the good rows, which is the same sentence as
     * {@see cannotPublish} arriving one step earlier. A list of customers missing one
     * customer is a shorter list; a process missing one step is an exit that reaches the
     * end with a department never having been asked, and nothing about it looks wrong.
     * The reasoning is recorded in full in module 02's plan.
     *
     * @param  list<string>  $problems
     */
    public static function cannotImport(string $path, array $problems): self
    {
        $listed = implode("\n  - ", $problems);

        return new self(
            "Nothing was imported from [{$path}]:\n  - {$listed}"
        );
    }

    /**
     * One row that cannot be turned into a step, in the words of the person who typed
     * it. Always caught and reported with its line number beside it, never on its own.
     */
    public static function thatRowIsWrong(string $why): self
    {
        return new self($why);
    }

    /**
     * Publishing is what a draft is for. A version that is already live, or that has
     * been retired, has cases reading it and cannot be handed round the cycle again.
     */
    public static function onlyADraftGoesLive(string $name, int $version, string $status): self
    {
        return new self(
            "[{$name}] version {$version} is {$status}, and only a draft can be made live."
        );
    }

    /**
     * The same rule as a process version, for the same reason: a live form has closed
     * steps reading it and cannot be handed round the cycle again.
     */
    public static function onlyADraftFormGoesLive(string $name, int $version, string $status): self
    {
        return new self(
            "The form [{$name}] version {$version} is {$status}, and only a draft can be made live."
        );
    }

    /**
     * A form with nothing on it would let a step claim to ask something and ask nothing,
     * and the step would then close on a decision nobody had to justify.
     */
    public static function aFormWithNoQuestionsCannotGoLive(string $name): self
    {
        return new self(
            "The form \"{$name}\" has no questions on it yet, so there is "
            .'nothing for a step to ask.'
        );
    }

    /**
     * An answer to a question this step does not ask.
     *
     * The reason it is refused rather than dropped: a case reads all its live steps'
     * answers together, so an answer written at the wrong step is an answer at every
     * step. The person holding IT's clearance writing finance's answer switches off the
     * finance clearance behind them, and the exit closes as though it happened.
     *
     * @param  list<string>  $unasked
     */
    public static function thatStepDoesNotAskThat(string $step, array $unasked): self
    {
        return new self(
            "[{$step}] does not ask ".implode(', ', $unasked)
            .', so that answer cannot be recorded against it.'
        );
    }

    /**
     * Answers that do not satisfy the step's own form — a required question left empty,
     * or an answer outside the limits the client wrote on it.
     *
     * Every problem at once, in the client's own words for each question, for the same
     * reason {@see cannotPublish} names every problem at once: being told about one,
     * fixing it, and being told about the next is a screen somebody gives up on.
     *
     * This is the check that used to live only on the queue screen, which meant a link
     * sent to somebody with no account, or a console command, filed an incomplete
     * clearance and the case closed as though it were complete. It is on the engine now,
     * so every writer passes through it.
     *
     * @param  list<string>  $problems
     */
    public static function cannotBeRecordedWithThoseAnswers(string $step, array $problems): self
    {
        $listed = implode("\n  - ", $problems);

        return new self(
            "[{$step}] cannot be recorded yet:\n  - {$listed}"
        );
    }

    /**
     * A list to choose from with nothing on it.
     *
     * The same invisible failure as everything else caught at publishing: the form goes
     * live, the step opens, and the one question on it cannot be answered by anybody, so
     * a required one leaves the exit open for ever with nothing on any screen to say why.
     *
     * @param  list<string>  $questions
     */
    public static function aQuestionWithNoChoicesCannotGoLive(string $name, array $questions): self
    {
        return new self(
            "The form \"{$name}\" asks ".implode(', ', $questions).' as a list to choose from, and no '
            .'choices have been written on it, so there would be nothing for anybody to pick.'
        );
    }

    /**
     * An answer whose shape is not the one its question takes.
     *
     * Only ever reachable by somebody writing an answer by hand rather than by filling
     * the card in, and it closes the same hole from both sides. A document question given
     * a list of words instead of a file would be a person naming any file on our disk as
     * their own clearance evidence. A file aimed at a question that asks for text would
     * be an upload nothing had checked the size or the kind of.
     *
     * @param  list<string>  $questions
     */
    public static function thatIsNotWhatTheQuestionTakes(string $step, array $questions): self
    {
        return new self(
            "On [{$step}], ".implode(', ', $questions).' — a question asking for a document takes '
            .'an attached file and nothing else, and every other question takes no file at all.'
        );
    }

    /**
     * A document the disk would not take.
     *
     * Storage reports a failed write by handing back nothing rather than by complaining,
     * so without this the step is approved and the answer records a file that is not
     * there — a clearance with no evidence behind it, which is the whole reason the
     * document was asked for.
     */
    public static function thatDocumentWasNotSaved(string $step, string $question): self
    {
        return new self(
            "The document attached to [{$question}] on [{$step}] could not be saved, so nothing "
            .'has been recorded. Attach it again, and tell us if it keeps happening.'
        );
    }

    /** A draft is edited in place; there is nothing yet for a new version to protect. */
    public static function aDraftIsEditedInPlace(string $name, int $version): self
    {
        return new self(
            "[{$name}] version {$version} is still a draft, so edit it directly rather than "
            .'starting a new version beside it.'
        );
    }

    /**
     * One unfinished draft at a time, so that two of them cannot be made live in turn
     * with the second quietly undoing the first.
     */
    public static function anUnfinishedDraftAlreadyExists(string $name, int $version): self
    {
        return new self(
            "[{$name}] already has version {$version} as an unfinished draft. Finish or discard "
            .'that one rather than starting another beside it.'
        );
    }

    /** A draft somebody made live, or threw away, while this person was still working on it. */
    public static function noLongerADraft(string $name, int $version): self
    {
        return new self(
            "Version {$version} of \"{$name}\" is no longer a draft. Somebody has made it live or discarded it since "
            .'you opened it. Open the process again to see it as it is now.'
        );
    }

    /** Two people on one draft: the second to save it, or to make it live, has not seen what the first did. */
    public static function somebodySavedItFirst(string $who, string $when): self
    {
        return new self(
            "{$who} saved this draft at {$when}, after you opened it. Nothing was changed, so that theirs is "
            .'not lost. Open it again to see what they did first.'
        );
    }

    /** The only version a company has of a process it cannot make again. */
    public static function theOnlyVersionStays(string $name): self
    {
        return new self("\"{$name}\" has never been made live, so this draft is the only one there is. Reset it instead.");
    }

    /**
     * A step, a question or a choice that something still needs.
     *
     * @param  list<string>  $why  one sentence each
     */
    public static function thatStays(string $named, array $why): self
    {
        return new self("\"{$named}\" cannot be deleted. ".implode(' ', $why));
    }

    /*
    | Running a case
    */

    /** A draft has not been checked yet and a retired version has cases reading it. */
    public static function onlyALiveProcessRuns(string $name, int $version, string $status): self
    {
        return new self(
            "[{$name}] version {$version} is {$status}, and a case can only be opened on a live process."
        );
    }

    /**
     * An exit is about somebody, and the whole audit claim rests on the case being pinned
     * to their job row as it stood at that moment.
     */
    public static function thisProcessNeedsAPerson(string $name): self
    {
        return new self("[{$name}] is about an employee, so a case cannot be opened without one.");
    }

    /** Read on the raise screen by whoever pressed the button, so it names the person. */
    public static function thePersonHasNoCurrentJobRow(string $person, string $process): self
    {
        return new self(
            "{$person} has no current job row, so their {$process} has no department, designation "
            .'or manager to record. HR adds one on the people screen.'
        );
    }

    public static function thisProcessIsNotAboutAPerson(string $name, string $subjectKind): self
    {
        return new self("[{$name}] is about {$subjectKind}, so a case on it cannot name a person.");
    }

    /**
     * A legal deadline is counted in working days against the office the person worked
     * in, so a process about anything other than a person has no calendar to count
     * against. Refused rather than stored with no deadlines beside it, which would put a
     * date on the case that nothing was ever worked out from.
     */
    public static function thisProcessHasNoLegalClock(string $name, string $subjectKind): self
    {
        return new self(
            "[{$name}] is about {$subjectKind} rather than a person, so it has no office "
            .'calendar and cannot carry a legal deadline.'
        );
    }

    /**
     * No office on the job row means no working-day calendar, and a settlement deadline
     * counted against no calendar is a wrong legal date rather than a missing one.
     */
    public static function theirJobRowNamesNoOffice(string $person): self
    {
        return new self(
            "{$person} has no office on their current job row, so there is no working-day calendar "
            .'to count their legal deadline against. HR sets their office on the people screen.'
        );
    }

    /**
     * Two open exits would give one person two legal deadlines. The database refuses the
     * second; this is the sentence whoever pressed the button reads.
     */
    public static function theyAlreadyHaveAnOpenCase(string $name): self
    {
        return new self("{$name} already has an exit open. It has to finish or be withdrawn before another one can be raised.");
    }

    /**
     * Whose turn it is, refused in one sentence. A step in a group nothing has reached, a
     * step that has already closed, and a step that this case skipped are the same answer
     * from where the person acting is standing.
     */
    public static function itIsNotThatStepsTurn(int $sequence): self
    {
        return new self("Step {$sequence} is not open on this case.");
    }

    public static function somebodyElseHasThatStep(string $step): self
    {
        return new self("[{$step}] has already been picked up by somebody else on this case.");
    }

    /**
     * The gate. Whoever asked is not one of the people this step was worked out to
     * belong to, so nothing of theirs is recorded against it.
     *
     * The message names the step and stops there. It does not say who *does* hold it,
     * because the person being refused is by definition not entitled to that answer —
     * and on an exit the names holding the clearances are what somebody guessing at an
     * organisation's shape would like to be told.
     */
    public static function thatStepIsNotYours(string $step): self
    {
        return new self("[{$step}] is not yours to act on.");
    }

    /**
     * A step whose actor has no account in this system, reached by somebody who has one.
     *
     * Refused for everybody with a login, including the client's own HR team: permission
     * to act on such a step is the signed link sent to the person's address and nothing
     * else, so an employee acting here would be recording a candidate's answers under an
     * employee's name.
     */
    public static function thatStepBelongsToSomebodyWithNoAccount(string $step): self
    {
        return new self(
            "[{$step}] is answered by somebody with no account in this system, through the "
            .'link sent to them. Nobody signed in can answer it for them.'
        );
    }

    /**
     * A case-level act attempted by the very person the case is about.
     *
     * The same signature resolution already refuses on a step: Rakesh cannot clear his own
     * exit, so he cannot make it go away, move the date its settlement is counted from, or
     * overrule a colleague holding one of its clearances either. Which *other* employees
     * may do those three things is a permission module 07's screens own; this is the half
     * that is settled and needs nothing built to know it.
     */
    public static function theCaseIsAboutThem(string $act): self
    {
        return new self("{$act} is not yours to do when the case is about you.");
    }

    public static function thatExitIsNotYoursToChange(): self
    {
        return new self('Only somebody who looks after exits for that part of the company can withdraw this exit or change its last working day.');
    }

    public static function thatHoldIsNotYoursToOverride(): self
    {
        return new self('Only somebody who looks after exits for that part of the company can override a hold on this exit.');
    }

    /**
     * Rakesh holding a hiring approval. Closing it as disputed or overriding it would pass
     * the approval, and the hire would go ahead with nobody having approved it.
     */
    public static function aHoldOnlyEndsThisWayOnAnExit(): self
    {
        return new self('A hold can be closed as disputed or overridden only on somebody\'s exit. Approve the step to release the hold.');
    }

    /**
     * Chandni holds finance and is an administrator. Overriding her own hold would record
     * HR overruling a department that is in fact her, so her two ways out are her own.
     */
    public static function youAreHoldingItYourself(string $step): self
    {
        return new self("You are holding [{$step}] yourself. Approve it to release the hold, or close it as disputed from your queue.");
    }

    /**
     * Deepak withdrawing his own exit once it has gone past his own say-so: his manager has
     * answered, HR has moved the date or handed his work on, or it was never his resignation
     * to withdraw.
     */
    public static function onlyHrCanWithdrawItNow(): self
    {
        return new self('Somebody has already acted on your exit, or it is not your resignation, so only HR can withdraw it now.');
    }

    public static function theLastWorkingDayHasPassed(string $name, string $day): self
    {
        return new self("{$name}'s last working day, {$day}, has passed, so the exit can no longer be withdrawn. Bringing them back is a rehire.");
    }

    /**
     * A cover being handed on to a third person.
     *
     * Priya, holding Rakesh's exits while he is away, cannot name Chandni to hold them
     * next. The reason is readability rather than trust: the person accountable for an
     * approval is meant to be findable in one hop.
     */
    public static function coverCannotBePassedOn(string $processKey): self
    {
        return new self(
            "Cover for [{$processKey}] would be a chain: over these dates one of these two "
            .'people is already covering somebody or is already being covered, and '
            .'cover cannot be passed on to a third person.'
        );
    }

    /**
     * @param  array<mixed>  $allowed
     */
    public static function outcomeNotOffered(string $step, string $outcome, array $allowed): self
    {
        return new self(
            "[{$step}] does not offer [{$outcome}]. It offers: ".implode(', ', $allowed).'.'
        );
    }

    /**
     * The two hold resolutions are produced by the two ways a hold ends, never picked
     * from a form — a record saying Finance approved a clearance Finance refused is worse
     * than no record at all.
     */
    public static function notSomethingAnyoneChooses(string $outcome): self
    {
        return new self(
            "[{$outcome}] is not something anyone chooses at a step. It is what resolving a hold records."
        );
    }

    public static function notAWayOutOfAHold(string $outcome): self
    {
        return new self("[{$outcome}] is not one of the two ways a hold ends.");
    }

    public static function thatStepIsNotOnHold(string $step, string $outcome): self
    {
        return new self("[{$step}] is not on hold, so it cannot be recorded as [{$outcome}].");
    }

    /**
     * A hold, a hold's ending and a cancellation all have to say why. Each of the three
     * is somebody overriding what the process would otherwise have done, and an override
     * with no reason on it is the skippable decision this rebuild exists to remove.
     */
    public static function needsAReason(string $act): self
    {
        return new self("{$act} has to say why.");
    }

    public static function aSendBackNeedsAStepToGoTo(string $step): self
    {
        return new self("Sending the case back from [{$step}] has to name the step it goes back to.");
    }

    public static function thisProcessHasNoSuchStep(int $sequence): self
    {
        return new self("This process has no step {$sequence}.");
    }

    /**
     * Steps in one group run at the same time, so neither can be the reason the other was
     * wrong, and a later step cannot be sent back to at all.
     */
    public static function aSendBackOnlyGoesBackwards(string $from, string $target): self
    {
        return new self(
            "[{$from}] cannot send the case back to [{$target}], which does not run before it."
        );
    }

    /** A step that names where it sends a case back sends it nowhere else (module 10 step 3). */
    public static function thatStepSendsBackOnlyTo(string $from, string $only): self
    {
        return new self("[{$from}] sends the case back only to [{$only}].");
    }

    /**
     * A cancellation is read years later, so it is stored rather than truncated — and
     * refused in a sentence rather than left to the database to answer with an error.
     */
    public static function thatReasonIsTooLong(int $limit): self
    {
        return new self("A reason can be at most {$limit} characters long.");
    }

    /**
     * A step this case skipped never ran, so sending the case back to it would reopen
     * nothing while the history claimed otherwise.
     */
    public static function thisCaseSkippedThatStep(string $from, string $target): self
    {
        return new self(
            "[{$from}] cannot send the case back to [{$target}], which this case never needed."
        );
    }

    public static function thisCaseHasAlreadyEnded(string $state): self
    {
        return new self("This case is {$state}, and nothing further can be recorded on it.");
    }

    public static function historyCannotChange(): self
    {
        return new self('A case history entry cannot be changed once it is written.');
    }

    public static function historyCannotBeRemoved(): self
    {
        return new self('A case history entry cannot be removed once it is written.');
    }

    /**
     * A handover asked for on a case that is not about anybody.
     *
     * A hiring request for a vacancy has no leaver, so there is no work, no roles and
     * nobody reporting to anyone for a successor to inherit.
     */
    public static function aHandoverNeedsSomebodyLeaving(): self
    {
        return new self('A handover can only be settled inside a case about the person leaving.');
    }

    public static function nobodySucceedsThemselves(string $name): self
    {
        return new self("{$name} cannot take over from themselves.");
    }

    /**
     * A successor whose account is switched off.
     *
     * Nothing resolves to a dead account, so the roles, the reporting lines and the
     * approvals would all be inherited into a hole and fall to the client's stand-in
     * without anybody having asked for that.
     */
    public static function theSuccessorCannotSignIn(string $name): self
    {
        return new self("{$name} cannot take the work on, because their account cannot sign in.");
    }

    /**
     * Somebody confirming that they themselves inherit a leaver's work.
     *
     * The plan has the leaver's manager nominating a successor and HR confirming it,
     * which is two other people. One person taking a branch's roles, approvals and
     * reporting lines on their own say-so is the signature the product exists to make
     * impossible.
     */
    public static function nobodyHandsTheWorkToThemselves(string $name): self
    {
        return new self("{$name} cannot be the one confirming that the work passes to them.");
    }

    /**
     * The answer that would finish an exit, while the leaver still has work the handover
     * would move. The sentence is the one the exit's page shows, so the two never disagree.
     */
    public static function theirWorkHasNotMovedOn(string $whatIsLeft): self
    {
        return new self($whatIsLeft);
    }

    /**
     * The answer that would finish an exit, while a figure a clearance filed never became a
     * line of the settlement. Nothing the person pressing can fix: the figure was filed some
     * way that skipped writing its line, and finishing would pay the leaver without it.
     */
    public static function aFigureNeverReachedTheSettlement(string $step, string $question): self
    {
        return new self("This exit cannot finish: [{$question}] on [{$step}] was filed but never reached the settlement.");
    }

    /**
     * A second handover asked for on somebody whose work has already moved on from this
     * exit.
     *
     * The first one took the roles, the reporting lines and the open approvals, so a
     * second finds nothing left to move and would record a handover that did nothing.
     * Whoever is correcting a wrong successor has to move the work on from the person
     * who actually holds it now, and is told who that is.
     */
    public static function theWorkHasAlreadyBeenHandedOn(string $leaver, string $successor, string $on): self
    {
        return new self(
            "{$leaver}'s work was handed to {$successor} on {$on}. To change that, hand it on from "
            ."{$successor} rather than starting again from {$leaver}."
        );
    }

    /**
     * A handover dated on or before the day one of the leaver's people started their
     * current job row, which leaves no room for that row to be closed off in front of it.
     */
    public static function theHandoverStartsTooEarly(string $name, string $rowBegan, string $handover): self
    {
        return new self(
            "The handover is dated {$handover}, and {$name}'s current job row already begins on "
            ."{$rowBegan}. Date the handover after that day."
        );
    }

    /**
     * A link that answers no step in this client company.
     *
     * Deliberately the same sentence as a link that has been used, has run out of time or
     * has been opened too often. A different one for each would let anybody holding a
     * guessed address learn which guesses were nearly right, and none of the four is worth
     * more to the person actually holding a real link — they all mean "ask for a new one".
     */
    public static function thatLinkNoLongerOpens(): self
    {
        return new self(
            'This link does not open anything any more. Links last a couple of days and stop '
            .'working once the answer has been given. Ask for a new one below.'
        );
    }

    /**
     * The same, for somebody with no email to send a new link to, who answers at HR's desk or
     * through a link HR sent on WhatsApp (module 10.2, P4, step 4's D4): HR makes another.
     */
    public static function thatLinkNoLongerOpensAskHr(string $company): self
    {
        return new self(
            'This link does not open anything any more. Links last a couple of days and stop '
            ."working once the answer has been given. Ask HR at {$company} for a new one."
        );
    }

    /**
     * Sending the link somewhere it can never arrive.
     *
     * The address is the one thing about an external step that the client has to have got
     * right in advance, and a step waiting on a link nobody was sent is indistinguishable
     * from a step somebody is simply slow to answer.
     */
    public static function thereIsNowhereToSendTheLink(string $step, string $about): self
    {
        return new self(
            "[{$step}] is answered by somebody with no account, and there is no personal email "
            ."address recorded for {$about} to send the link to."
        );
    }

    /**
     * Letters issued before the last working day. A relieving letter says the leaver is
     * relieved from that day, and issuing it closes the exit, after which the day cannot be
     * moved if they stay on longer (Ankit, 26 November 2026).
     */
    public static function notBeforeTheLastWorkingDay(string $about, string $day): self
    {
        return new self("{$about}'s letters can be issued from {$day}, the last working day.");
    }

    /**
     * A picture saved on the Letters screen whose file cannot be read. The letters would go
     * out without it, so none go and the step stays open.
     *
     * @param  string  $which  letterhead, footer or signature
     */
    public static function aLetterPictureCannotBeRead(string $which): self
    {
        $picture = $which === 'footer' ? 'footer strip' : $which;

        return new self(
            "The {$picture} saved on the Letters screen cannot be read, so no letter was issued. "
            ."Whoever writes the company's letters can upload it again there."
        );
    }

    /** A drawn document the documents disk would not take, so nothing was issued. */
    public static function aDocumentCouldNotBeStored(string $document): self
    {
        return new self("The {$document} could not be stored, so nothing was issued. Try again in a few minutes.");
    }

    /**
     * A new link asked for from an older link that has already been replaced.
     *
     * Only the newest link may ask for another, and the newest link is always the one the
     * person the step is waiting on is holding. Every older copy belongs to somebody else
     * by then — forwarded on, sitting in an archive, read out of a mailbox — and letting
     * one of those ask again would let whoever holds it replace the recipient's working
     * link as fast as they could press the button.
     *
     * Its own sentence rather than the shared one, because the person reading it has done
     * nothing wrong and the useful thing to tell them is where their live link is.
     */
    public static function aNewerLinkHasAlreadyGoneOut(): self
    {
        return new self(
            'A newer link for this step has already been sent to the same address. Look for the '
            .'most recent message — older links stop working as soon as a new one goes out.'
        );
    }

    /** A link asked for on a step that an employee answers by signing in. */
    public static function thatStepIsNotAnsweredByALink(string $step): self
    {
        return new self("[{$step}] is answered by an employee signing in, not by a link.");
    }

    /**
     * A link used to hold a step or send the case back.
     *
     * Both are an employee's moves and neither means anything from the outside: holding is
     * an argument between two departments that HR later resolves, and sending the case back
     * names an earlier step the person has never seen. Somebody with no account answers the
     * question they were asked and nothing else.
     */
    public static function aLinkOnlyAnswers(string $step, string $outcome): self
    {
        return new self("[{$outcome}] is not something the person answering [{$step}] can choose.");
    }

    /**
     * A chase pressed on a step nobody here can be chased about: it has moved on since the
     * page loaded, or the one person holding it is the one pressing.
     */
    public static function nobodyToChase(string $step): self
    {
        return new self("There is nobody to chase about {$step} just now.");
    }

    /**
     * A second chase about the same step on the same day. One per holder, per step, per
     * day, counted from the record of what was sent, so the button cannot become a way to
     * flood somebody whose own choice of when they are told it is already overriding.
     *
     * @param  list<string>  $names
     */
    public static function alreadyChasedToday(string $step, array $names): self
    {
        $who = implode(' and ', $names).(count($names) === 1 ? ' has' : ' have');

        return new self("{$who} already been chased about {$step} today. You can chase again tomorrow.");
    }

    /**
     * A chase pressed while the mail server would not take it. Said rather than reported as
     * sent. The product tries it again by itself, so it counts as the day's chase: pressing
     * again would reach them twice once the retry goes (settled with Ankit on 17 November
     * 2026).
     *
     * @param  list<string>  $names
     */
    public static function chaseDidNotGo(string $step, array $names): self
    {
        return new self('The email to '.implode(' and ', $names)." about {$step} did not go out just now. It will be tried again by itself over the next few hours.");
    }

    /**
     * The documents an exit issued, sent through their link to a leaver with no personal
     * address on record any more (module 09 step 4).
     */
    public static function thereIsNowhereToSendTheirDocuments(string $about): self
    {
        return new self("There is no personal email address recorded for {$about} to send the link to.");
    }

    /**
     * A link to a leaver's documents that has run out of time or opens, or been replaced.
     * One sentence for all three, as for a step's link, so a guessed address learns nothing.
     */
    public static function thatDocumentsLinkNoLongerOpens(): self
    {
        return new self(
            'This link does not open anything any more. Links last a couple of days and can be '
            .'opened a few times. Ask for a new one below.'
        );
    }

    /**
     * A documents page opened at HR's desk or sent on WhatsApp that has stopped, for somebody
     * with no personal email: no new link can be emailed, so HR makes another (module 10.2, D2,
     * step 4's D4).
     */
    public static function thatDocumentsLinkNoLongerOpensAskHr(string $company): self
    {
        return new self(
            'This link does not open anything any more. Links last a couple of days and can be '
            ."opened a few times. Ask HR at {$company} for a new one."
        );
    }

    /**
     * "Go through them with them" pressed by somebody who may not fill in that case
     * with them or may not open every document on the page, or with nothing waiting, or with a
     * personal email to send them to (module 10.2, D2).
     */
    public static function notDocumentsYouMayGoThrough(string $about): self
    {
        return new self("{$about}'s documents are not waiting to be gone through with them by you.");
    }

    /** An older link to a leaver's documents asking for a fresh one, as for a step's link. */
    public static function aNewerDocumentsLinkHasGoneOut(): self
    {
        return new self(
            'A newer link to these documents has already been sent to the same address. Look for '
            .'the most recent message — older links stop working as soon as a new one goes out.'
        );
    }

    /** HR sending the leaver a fresh link a second time in one day, as a chase is held to one. */
    public static function aFreshLinkAlreadyWentToday(string $about): self
    {
        return new self("A fresh link already went to {$about} today. You can send another tomorrow.");
    }

    /**
     * A document issued from the exit's page while it is still open, before its last working
     * day, once withdrawn, or once somebody at the company turned it down (step 5, P16).
     */
    public static function onlyOnceTheyHaveLeft(string $about): self
    {
        return new self("A document can be issued here only once {$about} has left: the exit closed and its last working day come. A withdrawn exit, or one turned down, takes none.");
    }

    /**
     * A document this person may not issue on this exit: not theirs to issue, not one issued
     * after the exit (the statement's figures were fixed when it closed), or not one they may
     * open themselves.
     */
    public static function notADocumentYouMayIssue(string $about): self
    {
        return new self("You cannot issue that document to {$about}.");
    }

    /** An upload that is not a PDF by its own bytes, or larger than a step's document may be (P21). */
    public static function theCertificateIsNotAPdf(int $megabytes): self
    {
        return new self("The certificate needs to be the PDF payroll produced, at most {$megabytes} MB.");
    }

    /** HR sending a link when nothing on it is waiting for an answer, from a page left open. */
    public static function everyDocumentIsAnswered(string $about): self
    {
        return new self("Every document issued to {$about} has been answered, so there is no link to send.");
    }

    /** A document answered again, through any link: an answer is given once (P9). */
    public static function thatDocumentIsAlreadyAnswered(string $document, string $answered): self
    {
        return new self("The {$document} has already been answered: {$answered}. An answer cannot be changed.");
    }

    /** An answer a document does not take, such as a letter "accepted". */
    public static function notAnAnswerThatDocumentTakes(string $document): self
    {
        return new self("The {$document} cannot be answered that way.");
    }

    /** Refusing the statement says why, in at least ten characters (P9), as the old tool did. */
    public static function aRefusalNeedsAReason(string $document, int $atLeast): self
    {
        return new self("Say why you are refusing the {$document}, in at least {$atLeast} characters.");
    }

    /** Declining an offer says why, in at least ten characters (P6), as refusing a statement does. */
    public static function aDeclineNeedsAReason(string $document, int $atLeast): self
    {
        return new self("Say why you are declining the {$document}, in at least {$atLeast} characters.");
    }

    /**
     * A link step answering a document when there is none waiting: the step that issues it
     * issued nothing, or it has already been answered some other way.
     */
    public static function nothingWaitsForThatAnswer(string $step, string $document): self
    {
        return new self("[{$step}] has no {$document} waiting for an answer.");
    }

    /*
    | Starting an onboarding from a hiring request (module 10 step 2)
    */

    /**
     * Starting an onboarding from a case that is not an approved hiring request, or by
     * somebody who neither raised it nor may add people to its department. One sentence for
     * all of them, since each is answered the same way: start from a request that is yours.
     */
    public static function notAnOnboardingYouMayStart(): self
    {
        return new self('Only an approved hiring request starts an onboarding, by whoever raised it or may add people to its department.');
    }

    /** Cancelling an onboarding as somebody who could not have started it (module 10 step 6, P24). */
    public static function notAnOnboardingYouMayCancel(): self
    {
        return new self('Only whoever raised its hiring request or may add people to its department can cancel this onboarding.');
    }

    public static function notAJoiningDateYouMayChange(): self
    {
        return new self('Only whoever raised its hiring request or may add people to its department can change its joining date.');
    }

    public static function theyHaveAnEmployeeRecordAlready(string $about): self
    {
        return new self("{$about} already has an employee record, so their joining date can no longer be changed here.");
    }

    /** A start past the request's positions, counting the onboardings started against it and not cancelled (P2). */
    public static function everyPositionIsStarted(int $positions, int $started): self
    {
        return new self('This hiring request is for '.$positions.' '.($positions === 1 ? 'position' : 'positions')
            .', and '.$started.' '.($started === 1 ? 'onboarding has' : 'onboardings have').' already been started from it.');
    }

    /** No onboarding switched on at this company, so a request has nothing to start. */
    public static function noOnboardingIsLive(): self
    {
        return new self('Your company has no onboarding switched on, so none can be started.');
    }

    /**
     * An onboarding started without the candidate's phone. Their email is the client's form's
     * to require: with none, HR fills their links in with them (module 10.2, D5).
     */
    public static function aCandidateNeedsAPhone(): self
    {
        return new self("An onboarding needs the candidate's phone, so HR can reach them.");
    }

    /**
     * "Fill in with them" pressed by somebody who may not fill in that case with them or open
     * the document the step shows, or on a step that is not the person's own, waiting, with no
     * email to send it to (module 10.2, P4).
     */
    public static function notOneYouMayFillIn(string $step): self
    {
        return new self("[{$step}] is not waiting to be filled in with them by you.");
    }

    /**
     * "Send on WhatsApp" pressed for somebody with no phone WhatsApp can open: none on record, or
     * one with no country code we can read (module 10.2 step 4, D2).
     */
    public static function noNumberWhatsAppCanOpen(string $who): self
    {
        return new self("There is no phone recorded for {$who} that WhatsApp can open. It needs the country code, such as +91.");
    }

    /**
     * A second onboarding for a candidate whose first is still open (module 10 step 7, P27),
     * named by their email, or with none by their first name and phone (module 10.2, P7).
     */
    public static function alreadyBeingOnboarded(string $who, int $requestNumber): self
    {
        return new self("{$who} is already being onboarded, from hiring request #{$requestNumber}.");
    }

    /** A file of candidates whose good lines would pass the request's positions (module 10 step 7, P2). */
    public static function moreInTheFileThanPositions(int $ready, int $room): self
    {
        return new self($ready.' '.($ready === 1 ? 'candidate' : 'candidates').' in the file could be started, and this hiring request has '
            .$room.' '.($room === 1 ? 'position' : 'positions').' left, so none were started.');
    }

    /** A file of more candidates than one press starts and emails (module 10 step 7). */
    public static function moreInTheFileThanOnePressStarts(int $lines, int $most): self
    {
        return new self('The file has '.number_format($lines)." candidates, and one file starts at most {$most}. Split it into smaller files.");
    }

    /** An onboarding whose first step always asks what a cell of text cannot answer (module 10 step 7). */
    public static function askedWhatAFileCannotAnswer(string $questions): self
    {
        return new self("The onboarding's first step asks for {$questions}, which a file cannot carry, so start these candidates one at a time.");
    }

    /** A file of candidates that cannot be read as one (module 10 step 7). */
    public static function notASheetOfCandidates(string $why): self
    {
        return new self($why.' Download the example file for the columns.');
    }

    /**
     * The step creating a new employee before their joining date on the company's own
     * calendar (module 10 step 4), as an exit's letters wait for the last working day.
     */
    public static function notBeforeTheJoiningDate(string $about, string $day): self
    {
        return new self("{$about}'s account can be created from {$day}, the joining date.");
    }

    /**
     * A candidate who is somebody already on the staff, by the same personal email or the
     * same name and date of birth (Ankit, 7 December 2026).
     */
    public static function theyAlreadyWorkHere(string $name): self
    {
        return new self("{$name} already works here, with the same personal email or the same name and date of birth. "
            .'Somebody already on the staff is not onboarded again.');
    }

    /**
     * A candidate who worked here before (P8): refused, naming who they were, until a client
     * asks for rehiring.
     */
    public static function theyWorkedHereBefore(string $name, ?string $until): self
    {
        return new self("{$name} worked here before".($until === null ? '' : ", until {$until}")
            .', with the same personal email or the same name and date of birth. Rehiring somebody is not possible yet.');
    }

    /** A new employee's work email that is not an email address at all. */
    public static function notAWorkEmail(string $typed): self
    {
        return new self('"'.$typed.'" is not an email address. The new employee signs in with their work email.');
    }

    /** A new employee's work email that another person here already signs in with. */
    public static function thatWorkEmailIsTaken(string $email, string $name): self
    {
        return new self("{$email} is already {$name}'s work email. Each person here signs in with their own.");
    }

    /** A new employee's code that another person here already holds. */
    public static function thatEmployeeCodeIsTaken(string $code, string $name): self
    {
        return new self("{$code} is already {$name}'s employee code.");
    }

    /** Something ticked on a get-ready step that another onboarding or person took first (P19). */
    public static function thatEquipmentIsNoLongerFree(string $step): self
    {
        return new self("Something ticked on [{$step}] is no longer free, so nothing was recorded. Reload the page to see what is.");
    }

    /** An item somebody else has, or another onboarding set aside, picked to assign (P19). */
    public static function thatEquipmentIsNotFree(string $item): self
    {
        return new self("{$item} is not free: somebody has it, or an onboarding has set it aside.");
    }

    /** Equipment kept by a role the person does not hold, or not in the company at all (P17). */
    public static function notEquipmentYouKeep(): self
    {
        return new self('That equipment is looked after by a role you do not hold.');
    }

    /** Equipment assigned on a day still to come, which an exit would already read as held. */
    public static function assignedOnADayToCome(): self
    {
        return new self('Equipment is assigned on a day already come. Pick today or an earlier day.');
    }

    /** "Mark returned" pressed by the person who has it, which their exit would read as returned. */
    public static function notYoursToMarkReturned(string $item): self
    {
        return new self("{$item} is yours, so somebody else who looks after it marks it returned.");
    }

    /** "Mark returned" pressed on equipment already returned. */
    public static function alreadyReturned(string $item): self
    {
        return new self("{$item} is already marked returned.");
    }

    /** Removing an item from the list while somebody has it or an onboarding set it aside (P21). */
    public static function onlyFreeEquipmentIsRemoved(string $item): self
    {
        return new self("{$item} is not free, so it stays on the list. Mark it returned first, or untick it on the onboarding.");
    }

    /*
    | A helpdesk saying a ticket is closed (module 11 step 3). Each sentence goes back to the
    | helpdesk, which keeps it in its own log of what it sent, for the company's IT person.
    */

    /** A number this helpdesk was never given back by us, such as Freshservice's "INC-4512". */
    public static function noTicketNumbered(string $helpdesk, string $number): self
    {
        return new self("No ticket {$number} was raised through {$helpdesk}. Send the ticket's number as {$helpdesk} gave it when the ticket was raised, such as 4512 rather than INC-4512.");
    }

    /** The same number on two steps still waiting, which only one of them can mean. */
    public static function thatTicketIsOnMoreThanOneStep(string $number): self
    {
        return new self("Ticket {$number} is on more than one step still waiting, so nothing was approved. Answer them in StartX.");
    }

    /** A step a closed ticket cannot finish: one it does not offer approval on, or one needing more than that. */
    public static function aClosedTicketCannotApprove(string $step): self
    {
        return new self("A closed ticket cannot approve [{$step}]. Its people answer it in StartX.");
    }

    /** A step somebody has put on hold, which is their argument and not the ticket's. */
    public static function aClosedTicketDoesNotEndAHold(string $step): self
    {
        return new self("[{$step}] is on hold, so the closed ticket did not approve it. Its people answer it in StartX.");
    }
}
