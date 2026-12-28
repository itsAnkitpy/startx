<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\CaseEvent;
use App\Models\EmployeeStatutoryId;
use App\Models\EmploymentRecord;
use App\Models\ProcessCase;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\PasswordLink;
use App\Settings\Settings;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use SensitiveParameter;
use Throwable;

/**
 * The candidate becoming an employee (module 10 step 4, P8): the onboarding's last step
 * creates the person from what the onboarding collected, and the one place PHP knows the
 * names those answers are kept under.
 *
 * Nothing is typed twice. The name, date of birth, personal email, phone and tax and bank
 * numbers are the candidate's own latest answers (P15); the department, designation and
 * employment type the hiring request's; the office, manager and joining date the onboarding's.
 * HR types only the work email, and the code, which comes filled in from the company's
 * pattern (P16). The equipment the get-ready steps set aside becomes theirs (module 10 step 6).
 */
final class NewEmployee
{
    /** The questions the account step asks, by the names the person's record keeps them under. */
    public const WorkEmail = 'work_email';

    public const EmployeeCode = 'employee_code';

    /** The candidate's own answer, by the name the person's record keeps it under (P15). */
    public const DateOfBirth = 'date_of_birth';

    /** The hiring request's answer, one of the values the person's job record knows. */
    public const EmploymentType = 'employment_type';

    /** What the candidate may leave out, copied onto their record beside their tax and bank numbers. */
    public const CopiedIfAsked = ['middle_name', 'last_name', self::DateOfBirth, ProcessCase::PersonalEmail];

    /** The company's code pattern: what every code starts with, and how many digits follow. */
    public const CodePrefix = 'employee_code_prefix';

    public const CodeDigits = 'employee_code_digits';

    /** What the case's history calls the account being created. */
    public const CreatedEvent = 'person_created';

    /**
     * The next code on the company's pattern: the prefix, then one more than the highest
     * number after it in any code already given, padded to the digits asked for.
     *
     * ponytail: reads every code starting with the prefix; a maximum taken in SQL when a
     * company has tens of thousands of rows.
     */
    public function nextCode(): string
    {
        $settings = app(Settings::class);
        $prefix = (string) $settings->get(self::CodePrefix);
        $digits = (int) $settings->get(self::CodeDigits);
        $pattern = '/^'.preg_quote($prefix, '/').'(\d+)$/';

        $highest = EmploymentRecord::query()
            ->where('employee_code', 'like', addcslashes($prefix, '%_\\').'%')
            ->pluck('employee_code')
            ->map(fn (string $code): int => preg_match($pattern, $code, $number) === 1 ? (int) $number[1] : 0)
            ->max() ?? 0;

        return $prefix.str_pad((string) ($highest + 1), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Refuse a candidate who is somebody here already, working or gone (Ankit, 7 December
     * 2026): the same personal email, or the same first name, last name and date of birth.
     * Accounts are switched off when people leave, never deleted, so a former employee is
     * still found. Asked when the onboarding starts, with the email alone since the date of
     * birth comes later, and again when the account is created.
     *
     * @param  array<string, mixed>  $answers  the onboarding's answers so far
     */
    public function refuseIfTheyAreKnown(array $answers): void
    {
        $earlier = $this->whoTheyMayAlreadyBe($answers);

        if ($earlier === null) {
            return;
        }

        if ($earlier->active) {
            throw ProcessRefused::theyAlreadyWorkHere($earlier->name);
        }

        $lastDay = EmploymentRecord::currentFor($earlier)?->last_working_day;

        throw ProcessRefused::theyWorkedHereBefore($earlier->name, $lastDay?->format('j F Y'));
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function whoTheyMayAlreadyBe(array $answers): ?User
    {
        $text = fn (string $question): string => mb_strtolower(trim((string) ($answers[$question] ?? '')));
        $email = $text(ProcessCase::PersonalEmail);
        $born = $text(self::DateOfBirth);
        $byName = $text('first_name') !== '' && $born !== '';

        if ($email === '' && ! $byName) {
            return null;
        }

        return User::query()
            ->where(function ($either) use ($email, $byName, $born, $text): void {
                if ($email !== '') {
                    $either->orWhereRaw('lower(personal_email) = ?', [$email]);
                }

                if ($byName) {
                    $either->orWhere(fn ($same) => $same
                        ->whereRaw('lower(first_name) = ?', [$text('first_name')])
                        ->whereRaw("lower(coalesce(last_name, '')) = ?", [$text('last_name')])
                        ->whereDate('date_of_birth', $born));
                }
            })
            ->orderByDesc('active')
            ->first();
    }

    /**
     * Create the person, their first job row and their ordinary role, and fill the case's
     * subject, inside the write answering the account step and so under the case's lock: a
     * second press finds the step answered and is refused.
     *
     * Refused, naming who, for somebody already here, a work email somebody signs in with, or
     * a code somebody holds. The database refuses the last two on its own as well. Their
     * password link goes once everything is saved.
     *
     * @param  array<string, mixed>  $answers  what the account step was answered with, its code filled
     */
    public function create(ProcessCase $case, array $answers, User $by): User
    {
        $all = [...$case->answersSoFar(), ...$answers];
        $id = fn (string $question): ?int => is_numeric($all[$question] ?? null) ? (int) $all[$question] : null;
        $text = fn (string $question): ?string => trim((string) ($all[$question] ?? '')) === '' ? null : trim((string) $all[$question]);

        $this->refuseIfTheyAreKnown($all);

        // Left empty, they never sign in (module 10.2, P1): no address to check, and no link.
        $email = $text(self::WorkEmail) === null ? null : mb_strtolower((string) $text(self::WorkEmail));
        $code = (string) $text(self::EmployeeCode);

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ProcessRefused::notAWorkEmail($email);
        }

        $hasTheEmail = $email === null ? null : User::query()->whereRaw('lower(work_email) = ?', [$email])->first();

        if ($hasTheEmail !== null) {
            throw ProcessRefused::thatWorkEmailIsTaken($email, $hasTheEmail->name);
        }

        $hasTheCode = EmploymentRecord::query()->whereNull('effective_to')->where('employee_code', $code)->with('user')->first();

        if ($hasTheCode !== null) {
            throw ProcessRefused::thatEmployeeCodeIsTaken($code, $hasTheCode->user->name);
        }

        $person = User::create([
            'first_name' => $text('first_name'),
            'middle_name' => $text('middle_name'),
            'last_name' => $text('last_name'),
            'date_of_birth' => $text(self::DateOfBirth),
            'work_email' => $email,
            'personal_email' => $text(ProcessCase::PersonalEmail),
            'personal_phone' => $text(ProcessCase::PersonalPhone),
            // Nobody knows it: they set their own from the link (P12).
            'password' => Str::random(64),
        ]);

        $record = $person->employmentRecords()->make([
            'employee_code' => $code,
            'org_unit_id' => $id('department'),
            'designation_id' => $id('designation'),
            'office_id' => $id(ProcessCase::CandidateOffice),
            'employment_type' => $text(self::EmploymentType) ?? 'permanent',
            'employment_status' => 'probation',
            'reports_to_id' => $id('reports_to'),
            'joining_date' => $text('joining_date'),
            'effective_from' => $text('joining_date'),
            'change_reason' => 'Joined',
        ]);
        $record->forceFill(['recorded_by' => $by->getKey()])->save();

        // The starter role that grants nothing, and nothing else (P8). Every company is given
        // it and it cannot be deleted.
        $person->roleAssignments()->create([
            'role_id' => Role::query()->where('key', Role::EmployeeKey)->firstOrFail()->getKey(),
        ]);

        // Their tax and bank numbers, kept encrypted on the onboarding (module 10 step 5), into
        // their own record through its rules, the only place they are shown from now on. A
        // number left unanswered, such as a UAN on a first job, makes no row.
        foreach (array_intersect_key($all, array_flip(EmployeeStatutoryId::Types)) as $kind => $kept) {
            if (is_string($kept)) {
                $person->statutoryIds()->create(['type' => $kind, 'value' => Crypt::decryptString($kept)]);
            }
        }

        $case->forceFill([
            'subject_user_id' => $person->getKey(),
            'subject_employment_record_id' => $record->getKey(),
        ])->save();
        $case->setRelation('subject', $person)->setRelation('subjectEmploymentRecord', $record);

        // What the get-ready steps set aside becomes theirs on the joining day, with the receipt
        // they answer "Received" (module 10 step 6). Once they are the case's subject, whom the
        // receipt names and its link reaches.
        (new Equipment)->assignTheSetAside($case, $person, (string) $text('joining_date'), $by);

        CaseEvent::create([
            'case_id' => $case->getKey(),
            'actor_id' => $by->getKey(),
            'type' => self::CreatedEvent,
            'payload' => ['name' => $person->name, 'work_email' => $email, 'employee_code' => $code],
        ]);

        $company = $case->tenant;

        if ($email !== null) {
            DB::afterCommit(fn () => $this->sendTheirPasswordLink($person, $company));
        }

        return $person;
    }

    /**
     * The new employee's first password link, to their work address (P12), through the same
     * table "Forgot password" uses, so it is kept only as a hash, works once and lapses.
     *
     * Signed on the company's own address, which is where the person is found, whatever
     * address the step was answered on.
     *
     * A mail server refusing it is written down rather than shown: the account is saved by
     * then, and the new employee asks again with "Forgot password".
     */
    private function sendTheirPasswordLink(User $person, Tenant $company): void
    {
        try {
            Password::broker()->sendResetLink(
                ['work_email' => $person->work_email],
                function (User $user, #[SensitiveParameter] string $token) use ($company): void {
                    $link = new PasswordLink($token);
                    $link->welcomeTo = $company->name;

                    URL::forceRootUrl(rtrim($company->addressFor(), '/'));

                    try {
                        $link->url = Filament::getPanel('admin')->getResetPasswordUrl($token, $user);
                    } finally {
                        URL::forceRootUrl(null);
                    }

                    $user->notify($link);
                },
            );
        } catch (Throwable $refused) {
            Log::warning('A new employee\'s password link could not be sent.', [
                'person' => $person->getKey(),
                'reason' => $refused->getMessage(),
            ]);
        }
    }
}
