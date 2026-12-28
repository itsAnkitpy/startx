<?php

namespace App\Process;

use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\IssuedDocument;
use App\Models\ProcessCase;
use App\Models\ProcessTemplate;
use App\Models\SettlementLine;

/**
 * The three processes a company starts with: an exit, an onboarding and a hiring request
 * (module 12 step 1).
 *
 * Written as drafts, so nothing can be raised on them until an administrator has filled the
 * jobs they wait on and pressed "Make live" (proposal 10). They are the company's own from
 * then on: a change here reaches companies made after it and nobody already here.
 *
 * What is in each was agreed with Ankit on 15 December 2026 from published processes
 * (proposals 5, 8 and 9). The demo companies keep their own, in their seeders.
 *
 * Every question's key differs across one process, because answers are pooled under it and two
 * steps asking `recovery_amount` would leave only the last.
 */
class StarterProcesses
{
    /** Each one's name and what it is about, by its key. */
    private const ReadyMade = [
        'exit' => ['Exit', 'employee'],
        Onboarding::Process => ['Onboarding', 'candidate'],
        Onboarding::HiringRequest => ['Hiring request', 'none'],
    ];

    /** Write all three for the client company in scope. Called once, as the company is made. */
    public static function seed(): void
    {
        foreach (self::ReadyMade as $key => [$name, $about]) {
            $process = new ProcessTemplate(['key' => $key, 'name' => $name, 'subject_kind' => $about]);

            // Neither is a field a screen may fill, so each is set here, as the import does.
            $process->version = 1;
            $process->status = ProcessTemplate::Draft;
            $process->save();

            self::fill($process);
        }
    }

    /** Whether there is a ready-made one to go back to. */
    public static function has(string $key): bool
    {
        return isset(self::ReadyMade[$key]);
    }

    /** Write the ready-made steps and questions into a draft that has none. */
    public static function fill(ProcessTemplate $draft): void
    {
        match ($draft->key) {
            'exit' => self::exit($draft),
            Onboarding::Process => self::onboarding($draft),
            Onboarding::HiringRequest => self::hiringRequest($draft),
        };
    }

    /**
     * Five departments clear side by side while the leaver confirms the handover, then HR's
     * final check, then the letters with the settlement statement.
     *
     * A clearance is approved or put on hold and never rejected, because a department cannot
     * refuse a resignation. The leaver only confirms, for the same reason: a "no" from them
     * would end their own exit.
     */
    private static function exit(ProcessTemplate $exit): void
    {
        $clearance = ['allowed_outcomes' => ['approved', 'held'], 'sla_hours' => 48];

        self::step($exit, 1, 1, 'Manager clearance', [
            ...$clearance,
            'assignee_rule' => ['kind' => 'reporting_manager'],
        ], self::form('manager_clearance', 'Manager clearance', [
            self::yesOrNo('handover_completed', 'Handover completed'),
            self::yesOrNo('manager_items_returned', 'Everything they held for the team returned'),
            ...self::recovery('manager'),
            self::remarks('manager_remarks', 'Anything the manager wants on the record'),
        ]));

        self::step($exit, 2, 1, 'Admin clearance', [
            ...$clearance,
            'assignee_rule' => self::anywhere('admin'),
        ], self::form('admin_clearance', 'Admin clearance', [
            self::yesOrNo('id_card_returned', 'ID card and keys returned'),
            self::remarks('id_card_reason', 'What did not come back, and why', self::when('id_card_returned', '=', false)),
            ...self::recovery('admin'),
            self::remarks('admin_remarks', 'Anything Admin wants on the record'),
        ]));

        self::step($exit, 3, 1, 'IT clearance', [
            ...$clearance,
            'assignee_rule' => self::anywhere('it'),
        ], self::form('it_clearance', 'IT clearance', [
            self::yesOrNo('it_equipment_returned', 'Laptop and other IT equipment returned'),
            self::remarks('it_equipment_reason', 'What did not come back, and why', self::when('it_equipment_returned', '=', false)),
            self::yesOrNo('accounts_switched_off', 'Email and other accounts switched off'),
            self::remarks('accounts_reason', 'Which are still open, and why', self::when('accounts_switched_off', '=', false)),
            ...self::recovery('it'),
            self::remarks('it_remarks', 'Anything IT wants on the record'),
        ]));

        self::step($exit, 4, 1, 'Finance clearance', [
            ...$clearance,
            'assignee_rule' => self::anywhere('finance_approver'),
        ], self::form('finance_clearance', 'Finance clearance', [
            self::yesOrNo('advances_settled', 'Advances and expenses settled'),
            ...self::recovery('finance'),
            ...self::payable('finance'),
            self::remarks('finance_remarks', 'Anything finance wants on the record'),
        ]));

        self::step($exit, 5, 1, 'HR clearance', [
            ...$clearance,
            'assignee_rule' => ['kind' => 'role_in_scope', 'role' => 'hr_head'],
        ], self::form('hr_clearance', 'HR clearance', [
            self::question('notice_shortfall_days', 'Notice period short by (days)', FormField::Number, ['validation' => ['min' => 0, 'max' => 180]]),
            self::money('notice_recovery_amount', 'Notice period shortfall to recover', SettlementLine::Recovery),
            self::money('encashment_payable_amount', 'Leave encashment payable to them', SettlementLine::Payable),
            ...self::recovery('hr'),
            ...self::payable('hr'),
            self::remarks('hr_remarks', 'Anything HR wants on the record'),
        ]));

        self::step($exit, 6, 1, 'Leaver confirms the handover', [
            ...self::byLink(),
            'allowed_outcomes' => ['approved'],
            'sla_hours' => 72,
        ], self::form('handover_confirmation', 'Handover confirmation', [
            self::remarks('handover_note', 'Anything you want on the record'),
            self::question('still_holds_something', 'Do you still have anything that belongs to the company?', FormField::Boolean),
            self::question('what_is_held', 'What is it, and when will you return it?', FormField::Textarea, ['required' => true, ...self::when('still_holds_something', '=', true)]),
        ]));

        self::step($exit, 7, 2, 'HR final check', [
            'assignee_rule' => ['kind' => 'role_in_scope', 'role' => 'hr_head'],
            'allowed_outcomes' => ['approved'],
            'sla_hours' => 24,
        ]);

        // No time limit: the letters wait for the last working day, whatever day that is.
        self::step($exit, 8, 3, "Issue the leaver's letters", [
            'assignee_rule' => ['kind' => 'role_in_scope', 'role' => 'hr_head'],
            'allowed_outcomes' => ['approved'],
            'on_complete' => [
                ['issue' => IssuedDocument::RelievingLetter],
                ['issue' => IssuedDocument::ExperienceLetter],
                ['issue' => IssuedDocument::SettlementStatement],
            ],
        ]);
    }

    /**
     * From an approved hiring request to an employee: the candidate's details, the manager, the
     * department head and HR, the offer and its answer, the appointment letter, IT and Admin
     * side by side, and the account.
     */
    private static function onboarding(ProcessTemplate $onboarding): void
    {
        $byHr = ['assignee_rule' => self::overTheDepartment('hr_head'), 'sla_hours' => 48];
        $approval = ['allowed_outcomes' => ['approved', 'rejected'], 'sla_hours' => 48];
        $contact = [
            self::question(ProcessCase::PersonalEmail, 'Personal email', FormField::Text, ['validation' => ['max_length' => 255]]),
            self::question(ProcessCase::PersonalPhone, 'Phone', FormField::Text, ['required' => true, 'validation' => ['max_length' => 30]]),
        ];

        self::step($onboarding, 1, 1, 'Start the onboarding', [
            'assignee_rule' => ['kind' => 'initiator'],
            'allowed_outcomes' => ['approved'],
        ], self::form('onboarding_start', 'Starting an onboarding', [
            self::question('first_name', 'First name', FormField::Text, ['required' => true, 'validation' => ['max_length' => 255]]),
            self::question('last_name', 'Last name', FormField::Text, ['validation' => ['max_length' => 255]]),
            ...$contact,
            self::question('joining_date', 'Joining date', FormField::Date, ['required' => true]),
            self::question(ProcessCase::CandidateOffice, 'Office', FormField::OfficePicker, ['required' => true]),
            self::question('reports_to', 'Reports to', FormField::UserPicker, ['required' => true]),
        ]));

        self::step($onboarding, 2, 2, 'Candidate checks their details', [
            ...self::byLink(),
            'allowed_outcomes' => ['approved'],
            'sla_hours' => 72,
        ], self::form('candidate_details', 'Your details', [
            ...$contact,
            self::question(NewEmployee::DateOfBirth, 'Date of birth', FormField::Date, ['required' => true]),
            self::question('pan', 'PAN, if you have one'),
            self::question('bank_account', 'Bank account number', FormField::Text, ['required' => true]),
            self::question('ifsc', 'IFSC of your bank branch', FormField::Text, ['required' => true]),
            self::question('universal_account_number', 'UAN (provident fund), if you have one'),
            self::question('last_relieving_letter', 'Relieving letter from your last employer, if you have one', FormField::File),
            self::question('provident_fund_nomination', 'Provident fund nomination, if you have filled one in', FormField::File),
        ]));

        self::step($onboarding, 3, 3, 'Manager review', [
            ...$approval,
            'assignee_rule' => ['kind' => 'reporting_manager', 'manager_from' => 'reports_to'],
        ]);

        self::step($onboarding, 4, 4, 'Department head approval', [
            ...$approval,
            'assignee_rule' => self::overTheDepartment('manager'),
        ]);

        self::step($onboarding, 5, 5, 'HR check before the offer', [
            ...$byHr,
            'allowed_outcomes' => ['approved', 'rejected', 'sent_back'],
            'on_complete' => [['send_back_to' => 3]],
        ], self::form('hr_check', 'HR check before the offer', [
            self::question('background_report', 'Reference or background report, if you have one', FormField::File),
            self::remarks('hr_check_remarks', 'Anything HR wants on the record'),
        ]));

        self::step($onboarding, 6, 6, 'Issue the offer', [
            ...$byHr,
            'allowed_outcomes' => ['approved', 'rejected'],
            'on_complete' => [['issue' => IssuedDocument::OfferLetter]],
        ], self::form('offer_terms', 'The offer', [
            // Named as the hiring request and the first step name them, so the latest one stands.
            self::question('annual_ctc', 'Annual pay offered', FormField::Money, ['required' => true]),
            self::question('joining_date', 'Joining date', FormField::Date, ['required' => true]),
        ]));

        self::step($onboarding, 7, 7, 'Candidate answers the offer', [
            ...self::byLink(),
            'allowed_outcomes' => ['approved', 'sent_back'],
            'sla_hours' => 72,
            'on_complete' => [['answer' => IssuedDocument::OfferLetter]],
        ]);

        self::step($onboarding, 8, 8, 'Issue the appointment letter', [
            ...$byHr,
            'allowed_outcomes' => ['approved'],
            'on_complete' => [['issue' => IssuedDocument::AppointmentLetter]],
        ]);

        foreach ([9 => ['it', 'IT'], 10 => ['admin', 'Admin']] as $sequence => [$role, $name]) {
            self::step($onboarding, $sequence, 9, "{$name} gets ready", [
                'assignee_rule' => self::anywhere($role),
                'allowed_outcomes' => ['approved'],
                'sla_hours' => 48,
            ], self::form("{$role}_ready", "What {$name} has ready", [
                self::question("{$role}_equipment", 'Equipment for them', FormField::Equipment),
                self::remarks("{$role}_ready_notes", 'What is ready for them'),
            ]));
        }

        self::step($onboarding, 11, 10, 'Create the employee', [
            ...$byHr,
            'allowed_outcomes' => ['approved'],
            'on_complete' => [['create' => 'person']],
        ], self::form('new_employee', 'The new employee', [
            // Left empty for somebody who never signs in.
            self::question(NewEmployee::WorkEmail, 'Work email', FormField::Text, ['validation' => ['max_length' => 255]]),
            self::question(NewEmployee::EmployeeCode, 'Employee code', FormField::Text, ['validation' => ['max_length' => 255]]),
        ]));
    }

    /**
     * Any manager raises it, the department head approves it, and the director too when the pay
     * is over the company's limit or nobody budgeted for the post.
     */
    private static function hiringRequest(ProcessTemplate $hiring): void
    {
        $approval = ['allowed_outcomes' => ['approved', 'rejected', 'sent_back'], 'sla_hours' => 48];

        self::step($hiring, 1, 1, 'Raise the request', [
            'assignee_rule' => self::anywhere('manager'),
            'allowed_outcomes' => ['approved'],
        ], self::form('hiring_request', 'Hiring request', [
            self::question('department', 'Which part of the company', FormField::OrgUnitPicker, ['required' => true]),
            self::question('designation', 'Designation', FormField::DesignationPicker, ['required' => true]),
            self::choice('replaces_a_leaver', 'Replacement or new headcount', [
                'replacement' => 'Replacing somebody who has left',
                'new_headcount' => 'New headcount',
            ]),
            self::question('positions', 'How many positions', FormField::Number, ['required' => true, 'validation' => ['min' => 1, 'max' => 50]]),
            self::yesOrNo('in_the_budget', "In this year's budget?"),
            self::question('annual_ctc', 'Annual pay offered', FormField::Money, ['required' => true]),
            self::choice('employment_type', 'Employment type', [
                'permanent' => 'Permanent',
                'contract' => 'Fixed-term contract',
                'intern' => 'Intern',
            ]),
            self::question('target_start_date', 'Wanted by', FormField::Date),
            self::question('justification', 'Why the role is needed', FormField::Textarea, ['required' => true, 'validation' => ['max_length' => 2000]]),
        ]));

        self::step($hiring, 2, 2, 'Department head approval', [
            ...$approval,
            'assignee_rule' => self::overTheDepartment('manager'),
        ]);

        self::step($hiring, 3, 3, 'Director approval', [
            ...$approval,
            'assignee_rule' => self::overTheDepartment('director'),
            'open_conditions' => [
                [['source' => 'payload', 'field' => 'annual_ctc', 'operator' => '>', 'setting' => 'hiring_director_threshold']],
                [['source' => 'payload', 'field' => 'in_the_budget', 'operator' => '=', 'value' => false]],
            ],
        ]);
    }

    /**
     * The next version of these questions, because a reset writes them beside the ones a live
     * process still asks.
     *
     * @param  list<array<string, mixed>>  $questions
     */
    private static function form(string $key, string $name, array $questions): FormDefinition
    {
        $form = new FormDefinition(['key' => $key, 'name' => $name]);
        $form->version = 1 + (int) FormDefinition::query()->where('key', $key)->max('version');
        $form->status = FormDefinition::Draft;
        $form->save();

        foreach ($questions as $position => $question) {
            FormField::create([...$question, 'form_definition_id' => $form->getKey(), 'sort_order' => $position + 1]);
        }

        return $form;
    }

    /** @param  array<string, mixed>  $rest */
    private static function step(ProcessTemplate $process, int $sequence, int $group, string $name, array $rest, ?FormDefinition $form = null): void
    {
        $process->steps()->create([
            ...$rest,
            'sequence' => $sequence,
            'group_no' => $group,
            'name' => $name,
            'form_definition_id' => $form?->getKey(),
        ]);
    }

    /** @return array{kind: string, role: string} */
    private static function anywhere(string $role): array
    {
        return ['kind' => 'role_global', 'role' => $role];
    }

    /** The role over the department the hiring request asked for. */
    private static function overTheDepartment(string $role): array
    {
        return ['kind' => 'role_in_scope', 'role' => $role, 'department_from' => 'department'];
    }

    /** @return array<string, mixed> */
    private static function byLink(): array
    {
        return ['participant_kind' => 'external', 'assignee_rule' => ['kind' => 'external']];
    }

    /**
     * @param  array<string, mixed>  $rest
     * @return array<string, mixed>
     */
    private static function question(string $key, string $label, string $type = FormField::Text, array $rest = []): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, ...$rest];
    }

    /** @return array<string, mixed> */
    private static function yesOrNo(string $key, string $label): array
    {
        return self::question($key, $label, FormField::Boolean, ['required' => true]);
    }

    /**
     * @param  array<string, mixed>  $rest
     * @return array<string, mixed>
     */
    private static function remarks(string $key, string $label, array $rest = []): array
    {
        return self::question($key, $label, FormField::Textarea, ['validation' => ['max_length' => 2000], ...$rest]);
    }

    /**
     * @param  array<string, string>  $choices  value => label
     * @return array<string, mixed>
     */
    private static function choice(string $key, string $label, array $choices): array
    {
        return self::question($key, $label, FormField::Select, [
            'required' => true,
            'options' => array_map(
                fn (string $value, string $shown): array => ['value' => $value, 'label' => $shown],
                array_keys($choices),
                $choices,
            ),
        ]);
    }

    /** @return array<string, mixed> */
    private static function money(string $key, string $label, string $settlesAs, ?string $reasonFrom = null): array
    {
        return self::question($key, $label, FormField::Money, ['settles_as' => $settlesAs, 'reason_from' => $reasonFrom]);
    }

    /** @return list<array<string, mixed>> what a department takes back from the leaver, and what for */
    private static function recovery(string $department): array
    {
        return [
            self::money("{$department}_recovery_amount", 'Amount to recover from them', SettlementLine::Recovery, "{$department}_recovery_reason"),
            self::remarks("{$department}_recovery_reason", 'What the recovery is for', self::when("{$department}_recovery_amount", 'is_set')),
        ];
    }

    /** @return list<array<string, mixed>> what the leaver is still owed, and what for */
    private static function payable(string $department): array
    {
        return [
            self::money("{$department}_payable_amount", 'Amount payable to them', SettlementLine::Payable, "{$department}_payable_reason"),
            self::remarks("{$department}_payable_reason", 'What the payment is for', self::when("{$department}_payable_amount", 'is_set')),
        ];
    }

    /** @return array{visible_if: list<list<array<string, mixed>>>} */
    private static function when(string $earlier, string $operator, mixed $value = null): array
    {
        $condition = ['field' => $earlier, 'operator' => $operator];

        return ['visible_if' => [[$operator === 'is_set' ? $condition : [...$condition, 'value' => $value]]]];
    }
}
