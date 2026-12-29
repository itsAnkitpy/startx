<?php

namespace App\Process;

use App\Authorization\Permission;
use App\Authorization\PermissionResolver;
use App\Exceptions\ProcessRefused;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\ProcessTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Starting an onboarding for one candidate from an approved hiring request (module 10
 * step 2, P2), never past its positions.
 *
 * The one place PHP knows what a hiring request is: the process it runs on, and the answers
 * it is read for by name, its department and how many positions it is for. Everything else
 * about it is still rows.
 *
 * **Whoever raised the request may start one, or anybody who may add people to the
 * department it names** (Ankit, 6 December 2026). Asked here, on the server, every time:
 * the button on the request's page is only a way in.
 */
final class Onboarding
{
    /** The process a hiring request runs on. */
    public const HiringRequest = 'hiring_request';

    /** The process an approved hiring request starts. */
    public const Process = 'onboarding';

    /**
     * What this product reads by name on the first step of each, so a company may reword it
     * and never leave it out (module 12, proposal 13). The names are the answers' own.
     */
    public const AskedOnTheFirstStep = [
        self::Process => [
            'first_name' => 'First name',
            ProcessCase::PersonalPhone => 'Phone',
            'joining_date' => 'Joining date',
            ProcessCase::CandidateOffice => 'Office',
            'reports_to' => 'Reports to',
        ],
        self::HiringRequest => [
            'department' => 'Which part of the company',
            'designation' => 'Designation',
            'positions' => 'How many positions',
        ],
    ];

    /**
     * The live onboarding, and only while its first step belongs to whoever starts it: a
     * start answers that step as them, so with anybody else holding it every press would be
     * refused.
     */
    public function process(): ?ProcessTemplate
    {
        $process = ProcessTemplate::query()
            ->where('key', self::Process)
            ->where('status', ProcessTemplate::Published)
            ->with('steps')
            ->first();

        return ($process?->steps->first()?->assignee_rule['kind'] ?? null) === 'initiator' ? $process : null;
    }

    /**
     * Whether this person may start an onboarding from this case: an approved hiring
     * request, closed by its last approval rather than turned down or withdrawn, and they
     * raised it or may add people to its department.
     */
    public function mayStart(User $person, ProcessCase $request): bool
    {
        if ($request->template->key !== self::HiringRequest
            || $request->state !== ProcessCase::Closed
            || $request->liveSteps->contains('outcome', 'rejected')) {
            return false;
        }

        if ((int) $request->initiated_by === (int) $person->getKey()) {
            return true;
        }

        $department = $request->answersSoFar()['department'] ?? null;
        $unit = is_numeric($department) ? OrgUnit::query()->find((int) $department) : null;

        return $unit !== null && app(PermissionResolver::class)->allows($person, Permission::CreatePerson, $unit);
    }

    /**
     * Whether this person may cancel this onboarding or change its joining date: whoever may
     * start one from the request it came from (module 10 step 6, P24, Ankit, 9 December 2026).
     */
    public function mayCancel(User $person, ProcessCase $onboarding): bool
    {
        return $onboarding->template->key === self::Process
            && $onboarding->hiringRequest !== null
            && $this->mayStart($person, $onboarding->hiringRequest);
    }

    /** How many positions the request is for. */
    public function positions(ProcessCase $request): int
    {
        return (int) ($request->answersSoFar()['positions'] ?? 0);
    }

    /**
     * The onboardings started from the request that still hold one of its positions: open
     * or finished. A cancelled one frees its position, and so does one turned down (Ankit,
     * 6 December 2026, as Oracle Recruiting and Greenhouse free an opening).
     */
    public function startedFrom(ProcessCase $request): int
    {
        return ProcessCase::query()
            ->where('hiring_request_id', $request->getKey())
            ->whereNull('cancelled_at')
            ->whereDoesntHave('liveSteps', fn (Builder $step) => $step->where('outcome', 'rejected'))
            ->count();
    }

    /**
     * Open an onboarding for one candidate and answer its first step with what was typed,
     * as one piece of work.
     *
     * **Under the request's own lock**, held to the end of the write, so two people starting
     * the last position in the same second cannot both pass the count: the second waits,
     * then counts the first.
     *
     * @param  array<string, mixed>  $answers  what was typed on the onboarding's first step
     */
    public function start(ProcessCase $request, User $by, array $answers): ProcessCase
    {
        $process = $this->process() ?? throw ProcessRefused::noOnboardingIsLive();

        return DB::transaction(function () use ($request, $by, $answers, $process): ProcessCase {
            $request = ProcessCase::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->mayStart($by, $request)) {
                throw ProcessRefused::notAnOnboardingYouMayStart();
            }

            $this->refuseIfAlreadyBeingOnboarded($answers);

            $positions = $this->positions($request);
            $started = $this->startedFrom($request);

            if ($started >= $positions) {
                throw ProcessRefused::everyPositionIsStarted($positions, $started);
            }

            $engine = new CaseEngine;
            $case = $engine->open($process, by: $by);
            $case->forceFill(['hiring_request_id' => $request->getKey()])->save();

            $engine->decide($case, (int) $process->steps->first()->sequence, 'approved', $by, $answers);

            // Whatever the company's own form asks, HR needs a way to reach them. The email is the
            // client's form's to require: with none, their links are filled in with them (module
            // 10.2, D5).
            $case->unsetRelation('liveSteps');
            $given = $case->answersSoFar();

            if (trim((string) ($given[ProcessCase::PersonalPhone] ?? '')) === '') {
                throw ProcessRefused::aCandidateNeedsAPhone();
            }

            // Somebody here already, working or gone, before anybody is asked anything about
            // them (module 10 step 4). Asked again when their account is created.
            (new NewEmployee)->refuseIfTheyAreKnown($given);

            return $case;
        });
    }

    /**
     * One candidate, one open onboarding (module 10 step 7, P27): refused when the personal
     * email, case ignored, is on an onboarding at this company still open and not cancelled.
     * Or, with an email or without, the same phone and first name, spaces and capitals ignored
     * (module 10.2, P7): one started with only a phone is found again once HR has the email.
     * Families share a phone, so the phone alone would turn back a helper's brother. A
     * turned-down one is closed. A finished one made the person, whom
     * {@see NewEmployee::refuseIfTheyAreKnown()} refuses.
     *
     * Matched on any of the case's answers, so the address the candidate corrected away from
     * still finds them. Mostly for the file: HR fixes its bad lines and uploads all of it again.
     *
     * ponytail: "+91 98765 43210" and "9876543210" are different phones here. Compare the last
     * ten digits if HR typing the same phone two ways proves common.
     *
     * @param  array<string, mixed>  $answers  what was typed on the onboarding's first step
     */
    public function refuseIfAlreadyBeingOnboarded(array $answers): void
    {
        $email = mb_strtolower(trim((string) ($answers[ProcessCase::PersonalEmail] ?? '')));
        $phone = self::squashed($answers[ProcessCase::PersonalPhone] ?? null);
        $firstName = self::squashed($answers['first_name'] ?? null);

        // Each way of matching, named as the refusal names it: the email first, so a match on
        // it says the address HR typed.
        $ways = [];

        if ($email !== '') {
            $ways[$email] = ["lower(payload->>'".ProcessCase::PersonalEmail."')" => $email];
        }

        if ($phone !== '' && $firstName !== '') {
            $ways[trim((string) $answers['first_name']).' on '.trim((string) $answers[ProcessCase::PersonalPhone])] = [
                "regexp_replace(lower(payload->>'".ProcessCase::PersonalPhone."'), '\\s', '', 'g')" => $phone,
                "regexp_replace(lower(payload->>'first_name'), '\\s', '', 'g')" => $firstName,
            ];
        }

        foreach ($ways as $who => $matches) {
            $open = ProcessCase::query()
                ->whereNotNull('hiring_request_id')
                ->whereNull('closed_at')
                ->whereNull('cancelled_at');

            foreach ($matches as $answer => $value) {
                $open->whereHas('liveSteps', fn (Builder $step) => $step->whereRaw("{$answer} = ?", [$value]));
            }

            $open = $open->with('hiringRequest')->first();

            if ($open !== null) {
                throw ProcessRefused::alreadyBeingOnboarded($who, (int) $open->hiringRequest->number);
            }
        }
    }

    /** An answer with its spaces taken out and its capitals lowered, as P7 compares a phone and a name. */
    public static function squashed(mixed $answer): string
    {
        return (string) preg_replace('/\s+/u', '', mb_strtolower(trim((string) $answer)));
    }
}
