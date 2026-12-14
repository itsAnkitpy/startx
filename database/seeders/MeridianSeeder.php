<?php

namespace Database\Seeders;

use App\Authorization\StarterRoles;
use App\Models\Delegation;
use App\Models\Designation;
use App\Models\EmploymentRecord;
use App\Models\EquipmentItem;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\IssuedDocument;
use App\Models\Office;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\SettlementLine;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TemplateCatalogue;
use App\Process\AssigneeResolver;
use App\Process\CaseEngine;
use App\Process\NewEmployee;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Meridian Logistics, with enough of a real company in it to see the engine working.
 *
 * A demo company rather than test fixtures. Everybody signs in, so the queue screen can
 * be looked at as each of them in turn and the answers compared — which is the only way
 * to check "whose turn is it" by hand rather than by reading a test name.
 *
 * The shape is deliberate. Two branches under one business line means a role held over
 * one branch can be seen not to reach the other. Two people sharing the HR head role over
 * Shimla means a shared queue can be seen to disappear from one person's list when the
 * other picks it up. And every open case's first step belongs to somebody different, so
 * no single sign-in shows everything.
 *
 * Everybody's password is the same and it is written in {@see self::Password}. This is a
 * seeder for a development machine and is never run anywhere else.
 */
class MeridianSeeder extends Seeder
{
    /** One password for every demo account, development machines only. */
    public const Password = 'startx-demo';

    /** The client company's own address is this, plus the domain in the environment. */
    public const Slug = 'meridian';

    /** What Meridian's exit posts to its HR channel as it is raised (module 11 step 1). */
    public const PostToTheHrChannel = [
        'action' => 'webhook.post',
        'connection' => 'hr-channel',
        'message' => '{{ case.what_it_is_about }} has started. Last working day: {{ case.last_working_day }}. {{ case.number }}: {{ case.link }}',
    ];

    /** The ticket Meridian's exit asks IT for as HR clearance opens (module 11 step 2). */
    public const AskItForTheLaptop = [
        'action' => 'ticket.create',
        'connection' => 'helpdesk',
        'title' => "Collect {{ case.person_name }}'s laptop",
        'details' => 'Last working day: {{ case.last_working_day }}. {{ case.number }}: {{ case.link }}',
    ];

    /** Closed once HR's final check is done, as HR clearance opened it. */
    public const CloseTheLaptopTicket = [
        'action' => 'ticket.close',
        'opened_by_step' => 2,
    ];

    public function run(): void
    {
        $this->platformSuperadmin();

        $meridian = Tenant::query()->firstOrCreate(
            ['slug' => self::Slug],
            ['name' => 'Meridian Logistics'],
        );

        TenantContext::run($meridian, function (): void {
            $units = $this->structure();
            $people = $this->people($units, $this->offices());

            $this->rolesTheyHold($people, $units);
            $this->theMessagesTheySend();

            // Nobody holds HR head over Pune, so Rohit's clearance has no one to fall to
            // unless the client has named a stand-in. Naming Chandni means the vacant
            // path can be watched landing somewhere with a warning on the case, rather
            // than being taken on trust from a test name.
            app(Settings::class)->set(AssigneeResolver::StandInSetting, (int) $people['chandni']->getKey());

            // The pattern every seeded code already follows, so a new employee's comes next.
            app(Settings::class)->set(NewEmployee::CodePrefix, 'EMP');

            $exit = $this->exitProcess();

            $this->casesAlreadyRunning($exit, $people);
            $this->theExitBuiltWithTheMistake($people);
            $hiring = $this->hiringRequestProcess();
            $this->hiringRequestsWaitingOnRakesh($hiring, $people, $units);
            $this->aHiringRequestAlreadyApproved($hiring, $people, $units);
            $this->onboardingProcess();
            $this->priyaCoveringRakeshWhileHeIsAway($people);
        });
    }

    /**
     * The messages this company sends, with one of them already in their own words.
     *
     * Meridian has rewritten the chase-up, which is what makes the wording screen worth
     * opening on a fresh demo: one row says the words are theirs and the rest say the
     * words are ours, so the difference is on screen rather than something to be set up
     * first. Their version is deliberately blunter than ours, which is what a real client
     * does to a chase-up their own staff have started ignoring.
     */
    private function theMessagesTheySend(): void
    {
        $templates = TemplateCatalogue::seed();

        $templates[TemplateCatalogue::StepReminderHolder]->update([
            'subject' => 'Second ask: {{ step.name }} on {{ case.number }}',
            'body' => <<<'TEXT'
                {{ person.name }},

                {{ step.name }} on {{ case.number }} is still open{{ step.on_behalf_of }} and is due by {{ step.due_at }}. Meridian is on the hook for a legal deadline behind it.

                Please clear it today: {{ case.link }}

                Meridian Logistics
                TEXT,
        ]);
    }

    /**
     * Rakesh is away for a fortnight and Priya holds his hiring approvals while he is.
     *
     * The one cover the demo ships, and it is set on the hiring request rather than on
     * exits deliberately: Priya already holds HR head over Shimla, so Rakesh's exits reach
     * her on her own account and a cover over them would change nothing anybody could
     * watch. The two hiring requests waiting on Rakesh reach him alone, through a role
     * only he holds — so with this row in place they appear in Priya's queue marked as
     * covering for him, and the day the dates run out they leave it again with nothing
     * having been run.
     *
     * The fortnight straddles today rather than sitting on fixed dates, so the cover is
     * live whenever the demo is rebuilt.
     *
     * @param  array<string, User>  $people
     */
    private function priyaCoveringRakeshWhileHeIsAway(array $people): void
    {
        Delegation::query()->create([
            'user_id' => $people['rakesh']->getKey(),
            'delegate_id' => $people['priya']->getKey(),
            'process_key' => 'hiring_request',
            'effective_from' => now()->subDays(3)->toDateString(),
            'effective_to' => now()->addDays(10)->toDateString(),
        ]);
    }

    /**
     * SummerHill's own login, which is not a client company account and lives in its own
     * table. Recreated here so that rebuilding the database from the migrations does not
     * lock the machine's owner out of the platform side.
     */
    private function platformSuperadmin(): void
    {
        DB::table('platform_users')->updateOrInsert(
            ['email' => 'ankit@summerhill.test'],
            [
                'name' => 'Ankit Sharma',
                'password' => Hash::make(self::Password),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    /**
     * One company, one business line, two branches. Two is the smallest number that shows
     * a role held over one branch not reaching the other.
     *
     * @return array{company: OrgUnit, north: OrgUnit, shimla: OrgUnit, pune: OrgUnit}
     */
    private function structure(): array
    {
        $company = OrgUnit::factory()->ofType('company')->create(['name' => 'Meridian Logistics']);
        $north = OrgUnit::factory()->under($company, 'business_line')->create(['name' => 'North Logistics']);

        return [
            'company' => $company,
            'north' => $north,
            'shimla' => OrgUnit::factory()->under($north, 'branch')->create(['name' => 'Shimla branch']),
            'pune' => OrgUnit::factory()->under($north, 'branch')->create(['name' => 'Pune branch']),
        ];
    }

    /**
     * Where people sit. A legal deadline is counted in working days against the office on
     * the person's own job row, so an exit cannot be opened for somebody who has none —
     * every demo person needs one.
     *
     * @return array{shimla: Office, pune: Office}
     */
    private function offices(): array
    {
        return [
            'shimla' => Office::factory()->named('Shimla office')->in('IN', 'IN-HP')->create(),
            'pune' => Office::factory()->named('Pune office')->in('IN', 'IN-MH')->create(),
        ];
    }

    /**
     * @param  array{company: OrgUnit, north: OrgUnit, shimla: OrgUnit, pune: OrgUnit}  $units
     * @param  array{shimla: Office, pune: Office}  $offices
     * @return array<string, User>
     */
    private function people(array $units, array $offices): array
    {
        // The client's own list of designations, because a job row points at an entry on
        // it rather than carrying typed words — and because the panel above every step's
        // form names the designation the person had when the case opened, which is blank
        // for anybody whose row points at nothing.
        $head = Designation::factory()->named('Regional Head')->create();
        $manager = Designation::factory()->named('Branch Manager')->create();
        $officer = Designation::factory()->named('Operations Officer')->create();

        $chandni = $this->person('Chandni Verma', $units['north'], $offices['pune'], $head);
        $rakesh = $this->person('Rakesh Menon', $units['shimla'], $offices['shimla'], $manager, $chandni);
        $priya = $this->person('Priya Nair', $units['shimla'], $offices['shimla'], $manager, $chandni);

        return [
            'chandni' => $chandni,
            'rakesh' => $rakesh,
            'priya' => $priya,
            'deepak' => $this->person('Deepak Iyer', $units['shimla'], $offices['shimla'], $officer, $rakesh),
            'anjali' => $this->person('Anjali Rao', $units['shimla'], $offices['shimla'], $officer, $rakesh),
            // On a fixed-term contract, so his exit shows the gratuity rule the Code has for
            // a contract that simply ends.
            'rohit' => $this->person('Rohit Menon', $units['pune'], $offices['pune'], $officer, $chandni, 'contract'),
        ];
    }

    /** Somebody with an address they can sign in with and a dated job row. */
    private function person(string $name, OrgUnit $unit, Office $office, Designation $designation, ?User $manager = null, string $type = 'permanent'): User
    {
        [$first] = explode(' ', $name, 2);

        $person = User::factory()
            ->named($name)
            ->create([
                'work_email' => strtolower($first).'@meridian.test',

                // The address that outlives the account, and the one a link for somebody
                // with no login is sent to. A leaver whose sign-in has been switched off
                // still has to confirm their own handover.
                'personal_email' => strtolower($first).'@personal.example',
                'password' => self::Password,
            ]);

        $row = EmploymentRecord::factory()->forPerson($person)->in($unit)->basedAt($office)
            ->designated($designation)->state(['employment_type' => $type]);

        $manager === null ? $row->create() : $row->reportingTo($manager)->create();

        return $person;
    }

    /**
     * Who holds what. Chandni and Priya are administrators because a client company keeps
     * at least two, and Rakesh and Priya share HR head over Shimla so that a queue with
     * two people in it can be watched changing hands.
     *
     * @param  array<string, User>  $people
     * @param  array{company: OrgUnit, north: OrgUnit, shimla: OrgUnit, pune: OrgUnit}  $units
     */
    private function rolesTheyHold(array $people, array $units): void
    {
        // Each demo role carries the actions the same role really carries on a client
        // company created through the platform, rather than being a name with nothing
        // behind it. Without them nobody in the demo may see a person's record, and the
        // screens that ask before they open would be shut to everybody.
        $starter = StarterRoles::definitions();

        $hrHead = Role::factory()->keyed('hr_head', 'HR head')
            ->withPermissions($starter['hr_head']['permissions'])->create();
        $administrator = Role::factory()->keyed(Role::AdministratorKey, 'Administrator')
            ->withPermissions($starter[Role::AdministratorKey]['permissions'])->create();
        $financeHead = Role::factory()->keyed('finance_head', 'Finance head')
            ->withPermissions($starter['finance_approver']['permissions'])->create();

        // Where every step of the exit goes when it runs past its own deadline. Held over
        // the whole company by one person, so a late Shimla clearance can be watched
        // appearing in her list beside the branch's own people rather than instead of them.
        $hrDirector = Role::factory()->keyed('hr_director', 'HR director')
            ->withPermissions($starter['hr_head']['permissions'])->create();

        $grant = function (Role $role, User $person, ?OrgUnit $unit) use (&$grant): void {
            $role->assignments()->create([
                'user_id' => $person->getKey(),
                'org_unit_id' => $unit?->getKey(),
                'includes_descendants' => false,
            ]);
        };

        // The two roles the hiring chain names. Neither is one a client starts with, which
        // is the point of them being here: a client adds the roles their own approvals
        // need, and nothing in our code knows either name. They carry no actions at all —
        // approving a step is not a granted action, it is whose job the step is — so what
        // these two demonstrate is exactly that separation.
        $lineOfBusiness = Role::factory()->keyed('lob_head', 'Line-of-business head')->create();
        $director = Role::factory()->keyed('director', 'Director')->create();

        // Who gets ready for somebody joining, on the onboarding, as the two roles above carry
        // no actions, and who keeps each team's equipment (module 10 step 6). Chandni holds both
        // over the whole company.
        $itHead = Role::factory()->keyed('it_head', 'IT head')->create();
        $adminHead = Role::factory()->keyed('admin_head', 'Admin head')->create();

        // The starter role that grants nothing, which every company created through the
        // platform has and a new employee is given when the onboarding creates them.
        Role::factory()->keyed(Role::EmployeeKey, 'Employee')->system()->create();

        $grant($hrHead, $people['rakesh'], $units['shimla']);
        $grant($hrHead, $people['priya'], $units['shimla']);
        $grant($financeHead, $people['chandni'], null);
        $grant($hrDirector, $people['chandni'], null);
        $grant($administrator, $people['chandni'], null);
        $grant($administrator, $people['priya'], null);

        // Rakesh holds line-of-business head over the Shimla branch, so a request naming
        // Shimla is his — and would climb to whoever holds that same role over North
        // Logistics if Shimla had nobody in it. Chandni holds director over the whole
        // company, so the expensive ones reach her whichever branch they name.
        $grant($lineOfBusiness, $people['rakesh'], $units['shimla']);
        $grant($director, $people['chandni'], null);
        $grant($itHead, $people['chandni'], null);
        $grant($adminHead, $people['chandni'], null);

        // A little of each team's equipment, so the get-ready steps have something to tick.
        // The laptops are left for the walk to add.
        EquipmentItem::create(['role_id' => $itHead->getKey(), 'asset_type' => 'Phone', 'tag' => 'PH-201']);
        EquipmentItem::create(['role_id' => $adminHead->getKey(), 'asset_type' => 'ID card', 'tag' => 'ID-101']);
        EquipmentItem::create(['role_id' => $adminHead->getKey(), 'asset_type' => 'ID card', 'tag' => 'ID-102']);
    }

    /**
     * The exit Meridian really runs: the leaver's manager accepts it, every clearance runs
     * at once, HR checks the whole thing, and HR issues the leaver's letters last.
     *
     * **The clearances are one group**, so HR, finance and the leaver's own confirmation
     * all open the moment the manager approves — usually on the day the person resigns,
     * which gives every department the whole notice period. HR's final check is the group
     * after, so it cannot open while any one of them is still outstanding. How many
     * clearances there are is the number of rows written here; Vertex writes seven.
     *
     * **Raising it answers no step.** The leaver may raise their own, and nobody answers a
     * step on their own case, so the first step is the manager's.
     *
     * **Every step an employee answers says where it goes when it runs late,** which is
     * the HR director over the whole company. A process without it is an email chain with
     * extra steps, and the escalation is only visible on a step that has gone past its
     * target.
     *
     * The leaver's confirmation is answered through a link to their personal address, the
     * only way a leaver answers anything on their own exit. Sent as the clearances open, it
     * is also the first proof the address on file still works, while they are still here
     * to correct it. It says nothing about running late on purpose — the only permission
     * on such a step is the link, so widening it to an employee would name people who
     * would then be refused.
     */
    private function exitProcess(): ProcessTemplate
    {
        $exit = ProcessTemplate::factory()->named('exit', 'Exit')->about('employee')->create();

        $lateItGoesTo = ['kind' => 'role_global', 'role' => 'hr_director'];

        // The HR channel hears of every exit as it is raised (module 11 step 1), once Meridian has
        // pasted its address under Connections as hr-channel. Until then nothing is posted.
        ProcessStep::factory()->of($exit)->at(1, 1)->named('Manager approval')
            ->offering('approved', 'rejected')->dueIn(48)->escalatingTo($lateItGoesTo)
            ->state([
                'assignee_rule' => ['kind' => 'reporting_manager'],
                'on_open' => [self::PostToTheHrChannel],
            ])->create();

        // IT is asked for the laptop as HR clearance opens, and the ticket is closed once HR's
        // final check is done (module 11 step 2), once Meridian has set up its helpdesk under
        // Connections as helpdesk.
        ProcessStep::factory()->of($exit)->at(2, 2)->named('HR clearance')
            ->asking($this->hrClearanceForm())
            ->heldByTheRole('hr_head')->offering('approved', 'rejected')->dueIn(48)
            ->escalatingTo($lateItGoesTo)->state(['on_open' => [self::AskItForTheLaptop]])->create();

        // Finance is the one step that can be put on hold, and it is the step the whole
        // hold exists for: money is still being argued about, so neither approving nor
        // rejecting is honest yet. Chandni holds it with a figure to recover, the clock
        // keeps running, and she answers it properly once the imprest card turns up.
        ProcessStep::factory()->of($exit)->at(3, 2)->named('Finance clearance')
            ->asking($this->financeClearanceForm())
            ->heldByTheRoleAnywhere('finance_head')->offering('approved', 'rejected', 'held')->dueIn(48)
            ->escalatingTo($lateItGoesTo)->create();

        ProcessStep::factory()->of($exit)->at(4, 2)->named('Leaver confirms the handover')
            ->asking($this->handoverConfirmationForm())
            ->external()->offering('approved', 'rejected')->dueIn(72)->create();

        ProcessStep::factory()->of($exit)->at(5, 3)->named('HR final check')
            ->heldByTheRole('hr_head')->offering('approved')->dueIn(24)
            ->escalatingTo($lateItGoesTo)->state(['on_complete' => [self::CloseTheLaptopTicket]])->create();

        // The leaver's letters go out last, and not before the last working day, which is
        // the day the relieving letter relieves them from (module 09 step 3). No time limit
        // of its own, since it cannot be done any sooner; the legal deadline runs underneath.
        ProcessStep::factory()->of($exit)->at(6, 4)->named('Issue the leaver\'s letters')
            ->heldByTheRole('hr_head')->offering('approved')
            ->issuing(IssuedDocument::RelievingLetter, IssuedDocument::ExperienceLetter, IssuedDocument::SettlementStatement)
            ->create();

        $exit->publish();

        return $exit;
    }

    /**
     * What HR asks when it clears an exit.
     *
     * Drawn from the old tool's own HR clearance screen — the ID card, what is being
     * recovered and why — but as rows in two tables rather than as columns on the exit
     * itself, which is the whole difference this module exists to make. Vertex Foods will
     * ask something different on the same step and nobody will write a migration.
     *
     * The photograph of the returned card is the demo's one attached document, and it is
     * asked only once somebody says the card came back — which is the whole point of
     * asking for it, and puts the two things this module has built so far on one card.
     */
    private function hrClearanceForm(): FormDefinition
    {
        $form = FormDefinition::factory()->named('hr_clearance', 'HR clearance')->create();

        FormField::factory()->on($form)->at(1)->required()
            ->asking('id_card_returned', 'ID card returned', FormField::Boolean)->create();

        FormField::factory()->on($form)->at(2)
            ->asking('id_card_photo', 'Photo or scan of the returned card', FormField::File)
            ->askedWhen('id_card_returned', '=', true)->create();

        FormField::factory()->on($form)->at(3)
            ->asking('notice_shortfall_days', 'Notice period short by (days)', FormField::Number)
            ->limitedBy(['min' => 0, 'max' => 180])->create();

        FormField::factory()->on($form)->at(4)
            ->asking('remarks', 'Anything HR wants on the record', FormField::Textarea)->create();

        $form->publish();

        return $form;
    }

    /**
     * What finance asks. Chandni holds this step for the whole company, so this is the
     * form on the card she opens — the imprest card back, what is owed each way, and why.
     *
     * Both money questions are `money` rather than `number` on purpose, and each says which
     * way its money goes: module 08 turns each answer into a line of the settlement when the
     * clearance passes, and a plain number cannot become one because nothing says whether it
     * is rupees or laptops.
     *
     * Two of the five are asked only in some cases, which is what the whole hiding rule is
     * for and is why they are on the demo. Nobody is asked how much to recover until they
     * say the imprest card did not come back, and nobody is asked what the recovery is for
     * until there is a figure to explain. Chandni holds this step for the company, so this
     * is the card the behaviour can actually be seen on.
     */
    private function financeClearanceForm(): FormDefinition
    {
        $form = FormDefinition::factory()->named('finance_clearance', 'Finance clearance')->create();

        FormField::factory()->on($form)->at(1)->required()
            ->asking('imprest_card_returned', 'Imprest card returned', FormField::Boolean)->create();

        FormField::factory()->on($form)->at(2)
            ->asking('recover_from_them', 'Amount to recover from them', FormField::Money)
            ->askedWhen('imprest_card_returned', '=', false)
            ->settlingAs(SettlementLine::Recovery, 'recovery_reason')->create();

        FormField::factory()->on($form)->at(3)
            ->asking('recovery_reason', 'What the recovery is for', FormField::Select)
            ->askedWhen('recover_from_them', 'is_set')
            ->choosing([
                'advance' => 'Salary advance',
                'imprest' => 'Imprest not settled',
                'asset' => 'Asset not returned',
                'other' => 'Something else',
            ])->create();

        FormField::factory()->on($form)->at(4)
            ->asking('pay_to_them', 'Amount payable to them', FormField::Money)
            ->settlingAs(SettlementLine::Payable)->create();

        FormField::factory()->on($form)->at(5)
            ->asking('remarks', 'Anything finance wants on the record', FormField::Textarea)->create();

        $form->publish();

        return $form;
    }

    /**
     * The one question the leaver is asked through their link.
     *
     * A form of its own rather than a box the link page invented, because an answer that
     * no step asked for is refused everywhere else in the product and this must not be
     * the exception. What he still holds is asked about only once he says he holds
     * something, and then he has to say what it is.
     */
    private function handoverConfirmationForm(): FormDefinition
    {
        $form = FormDefinition::factory()->named('handover_note', 'Handover confirmation')->create();

        FormField::factory()->on($form)->at(1)
            ->asking('note', 'Anything you want on the record', FormField::Textarea)
            ->limitedBy(['max_length' => 2000])->create();

        FormField::factory()->on($form)->at(2)
            ->asking('still_holds_something', 'Do you still have anything that belongs to the company?', FormField::Boolean)
            ->create();

        FormField::factory()->on($form)->at(3)->required()
            ->asking('what_is_held', 'What is it, and when will you return it?', FormField::Textarea)
            ->askedWhen('still_holds_something', '=', true)->create();

        FormField::factory()->on($form)->at(4)
            ->asking('photo_of_it', 'A photo of it, if you have one', FormField::File)
            ->askedWhen('still_holds_something', '=', true)->create();

        $form->publish();

        return $form;
    }

    /**
     * Three exits already running, each with a real last working day and so both legal
     * deadlines on it.
     *
     * Each is past its manager's approval and into its clearances — Rakesh accepted
     * Anjali's and Deepak's, Chandni accepted Rohit's — and no single sign-in shows the whole
     * picture. Anjali's was accepted far enough back that her clearances have already blown
     * their deadline, which is what puts the overdue marking on the queue screen where it
     * can be seen rather than taken on trust. An exit waiting on its manager is what the
     * raise screen makes.
     *
     * Rohit is on a fixed-term contract that is simply ending, so his is the one exit with
     * a gratuity deadline despite barely two years' service — the Code waives the years for
     * exactly that ending. The other three are resignations short of five years, and owe
     * none.
     *
     * The dates count from today, so the deadlines on screen are always ahead whenever the
     * demo is rebuilt.
     *
     * @param  array<string, User>  $people
     */
    private function casesAlreadyRunning(ProcessTemplate $exit, array $people): void
    {
        $engine = new CaseEngine;
        $inDays = fn (int $days): string => now()->addDays($days)->toDateString();

        $anjalis = $engine->open($exit, $people['anjali'], $people['chandni'], $inDays(30), 'resignation');
        $engine->decide($anjalis, 1, 'approved', $people['rakesh']);

        // Backdated after the fact rather than opened in the past, because the engine
        // stamps the moment a case opens and its clearances' clocks count from the moment
        // her manager approved it. Five days against a two-day target is what puts a real
        // overdue marker on the queue screen instead of asking anybody to believe one would
        // appear.
        $anjalis->forceFill(['opened_at' => now()->subDays(5)])->save();
        $anjalis->steps()->where('sequence', 1)->sole()->forceFill(['acted_at' => now()->subDays(5)])->save();

        // Rakesh, his manager, has accepted Deepak's, so HR and finance are clearing it.
        $deepaks = $engine->open($exit, $people['deepak'], $people['chandni'], $inDays(21), 'resignation');
        $engine->decide($deepaks, 1, 'approved', $people['rakesh']);

        // Chandni, his manager, has accepted Rohit's, so its clearances are open — and
        // nobody holds HR head over Pune, so his HR clearance falls to the stand-in with a
        // warning on the case, where the vacant path can be watched.
        $rohits = $engine->open($exit, $people['rohit'], $people['chandni'], $inDays(14), 'fixed_term_ended');
        $engine->decide($rohits, 1, 'approved', $people['chandni']);

        $this->rakeshsExitWaitingOnHisOwnAnswer($engine, $exit, $people, $inDays(7));
    }

    /**
     * A fourth exit, Rakesh's, already cleared by everybody who works here and waiting on
     * the one person who does not: Rakesh himself, at his personal address, through a link.
     * HR's final check waits behind it.
     *
     * Driven forward by actually deciding the steps as the people who hold them, rather
     * than by writing rows — so the state it leaves behind is a state the engine can
     * produce, and the link goes out the way it does for any client: the moment the
     * clearances open.
     *
     * Nobody can answer the step it is waiting on, which is the point of it: a step
     * answered by somebody with no account has no resolved set at all, so the whole company
     * can see the exit is waiting and not one of them can answer it.
     *
     * @param  array<string, User>  $people
     */
    private function rakeshsExitWaitingOnHisOwnAnswer(CaseEngine $engine, ProcessTemplate $exit, array $people, string $lastWorkingDay): void
    {
        $rakeshs = $engine->open($exit, $people['rakesh'], $people['chandni'], $lastWorkingDay, 'resignation');

        // His manager accepts it, which opens every clearance and sends him the link.
        $engine->decide($rakeshs, 1, 'approved', $people['chandni']);

        // Priya, because Rakesh holds HR head over Shimla himself and can never clear his
        // own exit. Then finance. Each clearance is answered, not merely approved — a demo
        // with the boxes empty would show clearances that were never actually given.
        $engine->decide($rakeshs, 2, 'approved', $people['priya'], ['id_card_returned' => true]);
        $engine->decide($rakeshs, 3, 'approved', $people['chandni'], ['imprest_card_returned' => true]);

        $this->command?->info('Rakesh has to confirm his own handover, and has no login. His link is in Mailpit, at localhost:8025.');
    }

    /**
     * The hiring request: raise it, the branch approves it, and the director approves the
     * expensive ones as well.
     *
     * The whole of it is rows. Nothing in PHP knows what a hiring request is, which is the
     * claim this process exists to make — the same three tables that carry Meridian's exit
     * and Vertex's seven clearances carry this too.
     *
     * **Both approvals are scoped from the department the request itself names.** A case
     * about a vacancy has no job row for the engine to read a department from, so without
     * that the approvals would resolve to nobody and the request could never be approved.
     * The alternative was sending them to whoever holds the role anywhere in the company,
     * which in a client with three business lines puts one request in three inboxes.
     *
     * **The director's step opens on a figure the client can change**, compared against
     * the salary threshold in their own settings rather than a number written here. The
     * case freezes that threshold when it opens, so changing it moves the next request and
     * leaves the ones in flight where they are.
     *
     * **Both approvals can send the request back**, which is the third thing an approver
     * can do with a wrong figure and the only one that keeps the request alive: rejecting
     * it ends the case and Anjali starts again from nothing. The branch approval has one
     * place to send it — back to her — and the director's has two, which is the only case
     * in the demo where anybody is asked to choose.
     */
    private function hiringRequestProcess(): ProcessTemplate
    {
        $hiring = ProcessTemplate::factory()->named('hiring_request', 'Hiring request')->about('none')->create();

        ProcessStep::factory()->of($hiring)->at(1, 1)->named('Raise request')
            ->asking($this->hiringRequestForm())
            ->heldBy('anjali@meridian.test')->offering('approved')->create();

        ProcessStep::factory()->of($hiring)->at(2, 2)->named('Line-of-business approval')
            ->heldByTheRole('lob_head', 'department')
            ->offering('approved', 'rejected', 'sent_back')->dueIn(48)->create();

        ProcessStep::factory()->of($hiring)->at(3, 3)->named('Director approval')
            ->heldByTheRole('director', 'department')
            ->offering('approved', 'rejected', 'sent_back')->dueIn(48)
            ->happensWhen([[
                'source' => 'payload', 'field' => 'annual_ctc',
                'operator' => '>', 'setting' => 'hiring_director_threshold',
            ]])->create();

        $hiring->publish();

        return $hiring;
    }

    /**
     * The eight questions a hiring request asks.
     *
     * Two of them do more than record something. The department decides who both
     * approvals go to, and the salary decides whether the director is asked at all — so
     * the two questions that drive the whole chain are questions on a form a client owns,
     * not settings in our code.
     *
     * Whether the role replaces somebody who has left is here because every comparable
     * product asks it and this form did not. Greenhouse re-runs a job's approval when it
     * changes, which is its own answer to how much an approver's decision rests on it.
     */
    private function hiringRequestForm(): FormDefinition
    {
        $form = FormDefinition::factory()->named('hiring_request', 'Hiring request')->create();

        FormField::factory()->on($form)->at(1)->required()
            ->asking('department', 'Which part of the company', FormField::OrgUnitPicker)->create();

        FormField::factory()->on($form)->at(2)->required()
            ->asking('designation', 'Designation', FormField::DesignationPicker)->create();

        FormField::factory()->on($form)->at(3)->required()
            ->asking('replaces_a_leaver', 'Replacement or new headcount', FormField::Select)
            ->choosing([
                'replacement' => 'Replacing somebody who has left',
                'new_headcount' => 'New headcount',
            ])->create();

        FormField::factory()->on($form)->at(4)->required()
            ->asking('positions', 'How many positions', FormField::Number)
            ->limitedBy(['min' => 1, 'max' => 50])->create();

        FormField::factory()->on($form)->at(5)->required()
            ->asking('annual_ctc', 'Annual CTC offered', FormField::Money)->create();

        FormField::factory()->on($form)->at(6)->required()
            ->asking('employment_type', 'Employment type', FormField::Select)
            ->choosing([
                'permanent' => 'Permanent',
                'contract' => 'Fixed-term contract',
                'intern' => 'Intern',
            ])->create();

        FormField::factory()->on($form)->at(7)
            ->asking('target_start_date', 'Wanted by', FormField::Date)->create();

        FormField::factory()->on($form)->at(8)->required()
            ->asking('justification', 'Why the role is needed', FormField::Textarea)
            ->limitedBy(['max_length' => 2000])->create();

        $form->publish();

        return $form;
    }

    /**
     * Two hiring requests already raised and both waiting on Rakesh, one under the
     * client's salary threshold and one over it.
     *
     * Two rather than one so that both branches of the chain can be clicked straight
     * away: approving the cheaper one finishes it there and then, and approving the
     * expensive one hands it to Chandni instead. One request would show only whichever
     * branch it happened to take.
     *
     * Anjali raises both. She holds no role and has no queue of her own, which is the
     * point — anybody may ask for a hire, and the approvals are somebody else's.
     *
     * @param  array<string, User>  $people
     * @param  array{company: OrgUnit, north: OrgUnit, shimla: OrgUnit, pune: OrgUnit}  $units
     */
    private function hiringRequestsWaitingOnRakesh(ProcessTemplate $hiring, array $people, array $units): void
    {
        $engine = new CaseEngine;
        $wanted = now()->addMonths(2)->format('Y-m-d');

        $raise = function (array $answers) use ($engine, $hiring, $people): void {
            $request = $engine->open($hiring, by: $people['anjali']);

            $engine->decide($request, 1, 'approved', $people['anjali'], $answers);
        };

        $raise([
            'department' => $units['shimla']->getKey(),
            'designation' => $this->designationCalled('Operations Officer'),
            'replaces_a_leaver' => 'replacement',
            'positions' => 1,
            'annual_ctc' => 900000,
            'employment_type' => 'permanent',
            'target_start_date' => $wanted,
            'justification' => 'Replacing Deepak Iyer, whose exit is already running.',
        ]);

        $raise([
            'department' => $units['shimla']->getKey(),
            'designation' => $this->designationCalled('Branch Manager'),
            'replaces_a_leaver' => 'new_headcount',
            'positions' => 1,
            'annual_ctc' => 2400000,
            'employment_type' => 'permanent',
            'target_start_date' => $wanted,
            'justification' => 'Second manager for the Shimla branch as the depot volumes grow.',
        ]);
    }

    /**
     * A third hiring request, already approved, so an onboarding can be started from it
     * straight away: Anjali raised it, so it is hers to start, and Rakesh and Priya hold HR
     * over Shimla, so it is theirs too. One position, so a second start can be watched being
     * refused.
     *
     * @param  array<string, User>  $people
     * @param  array{company: OrgUnit, north: OrgUnit, shimla: OrgUnit, pune: OrgUnit}  $units
     */
    private function aHiringRequestAlreadyApproved(ProcessTemplate $hiring, array $people, array $units): void
    {
        $engine = new CaseEngine;
        $request = $engine->open($hiring, by: $people['anjali']);

        $engine->decide($request, 1, 'approved', $people['anjali'], [
            'department' => $units['shimla']->getKey(),
            'designation' => $this->designationCalled('Operations Officer'),
            'replaces_a_leaver' => 'new_headcount',
            'positions' => 1,
            'annual_ctc' => 650000,
            'employment_type' => 'permanent',
            'target_start_date' => now()->addMonth()->format('Y-m-d'),
            'justification' => 'A night-shift operations officer for the Shimla depot.',
        ]);

        // Under the director's threshold, so the branch's approval finishes it.
        $engine->decide($request, 2, 'approved', $people['rakesh']);
    }

    /**
     * Meridian's onboarding, as far as module 10 has built it: whoever starts it from an
     * approved hiring request types the candidate's details, and the candidate checks their
     * email and phone through a link to that email. The manager they will report to reviews
     * them, the branch's line-of-business head approves, HR verifies and may send it back to
     * the manager, HR issues the offer, and the candidate accepts it or declines it through a
     * link, a decline coming back to HR for a revised offer. HR issues the appointment letter,
     * which the candidate marks received through the documents link; IT and Admin get ready
     * side by side, ticking the free equipment their role keeps; and from the joining date HR
     * creates the account, which assigns that equipment and closes it.
     *
     * The first step is answered as the onboarding opens, by whoever started it, whose right
     * to is asked of the request before anything opens. The office picked there is the
     * calendar every step's deadline counts against, as an employee's office is on an exit.
     *
     * The approvals find the branch from the hiring request's own department, which an
     * onboarding reads beneath its answers. Every step an employee answers goes to the HR
     * director when it runs late, as on the exit; the candidate's own steps go to nobody else,
     * since only the link can answer them, and they are chased with a fresh link instead.
     */
    private function onboardingProcess(): void
    {
        $onboarding = ProcessTemplate::factory()->named('onboarding', 'Onboarding')->about('candidate')->create();

        $lateItGoesTo = ['kind' => 'role_global', 'role' => 'hr_director'];

        ProcessStep::factory()->of($onboarding)->at(1, 1)->named('Start the onboarding')
            ->asking($this->onboardingStartForm())
            ->heldByWhoeverStartedIt()->offering('approved')->create();

        ProcessStep::factory()->of($onboarding)->at(2, 2)->named('Candidate checks their details')
            ->asking($this->candidateDetailsForm())
            ->external()->offering('approved')->dueIn(72)->create();

        ProcessStep::factory()->of($onboarding)->at(3, 3)->named('Manager review')
            ->heldByTheManagerNamedIn('reports_to')
            ->offering('approved', 'rejected')->dueIn(48)->escalatingTo($lateItGoesTo)->create();

        ProcessStep::factory()->of($onboarding)->at(4, 4)->named('Line-of-business approval')
            ->heldByTheRole('lob_head', 'department')
            ->offering('approved', 'rejected')->dueIn(48)->escalatingTo($lateItGoesTo)->create();

        ProcessStep::factory()->of($onboarding)->at(5, 5)->named('HR verification')
            ->heldByTheRole('hr_head', 'department')->sendingBackTo(3)
            ->offering('approved', 'rejected', 'sent_back')->dueIn(48)->escalatingTo($lateItGoesTo)->create();

        ProcessStep::factory()->of($onboarding)->at(6, 6)->named('Issue the offer')
            ->asking($this->offerTermsForm())
            ->heldByTheRole('hr_head', 'department')->issuing(IssuedDocument::OfferLetter)
            ->offering('approved', 'rejected')->dueIn(48)->escalatingTo($lateItGoesTo)->create();

        ProcessStep::factory()->of($onboarding)->at(7, 7)->named('Candidate answers the offer')
            ->external()->answering(IssuedDocument::OfferLetter)
            ->offering('approved', 'sent_back')->dueIn(72)->create();

        ProcessStep::factory()->of($onboarding)->at(8, 8)->named('Issue the appointment letter')
            ->heldByTheRole('hr_head', 'department')->issuing(IssuedDocument::AppointmentLetter)
            ->offering('approved')->dueIn(48)->escalatingTo($lateItGoesTo)->create();

        ProcessStep::factory()->of($onboarding)->at(9, 9)->named('IT gets ready')
            ->asking($this->readyForm('it_ready', 'What IT has ready'))
            ->heldByTheRoleAnywhere('it_head')->offering('approved')->dueIn(48)->escalatingTo($lateItGoesTo)->create();

        ProcessStep::factory()->of($onboarding)->at(10, 9)->named('Admin gets ready')
            ->asking($this->readyForm('admin_ready', 'What Admin has ready'))
            ->heldByTheRoleAnywhere('admin_head')->offering('approved')->dueIn(48)->escalatingTo($lateItGoesTo)->create();

        ProcessStep::factory()->of($onboarding)->at(11, 10)->named('Create the employee')
            ->asking($this->newEmployeeForm())
            ->heldByTheRole('hr_head', 'department')->creatingThePerson()
            ->offering('approved')->dueIn(48)->escalatingTo($lateItGoesTo)->create();

        $onboarding->publish();
    }

    /**
     * The candidate as whoever starts the onboarding knows them, by the names the person's
     * record uses, and where they will work and whom they will report to.
     */
    private function onboardingStartForm(): FormDefinition
    {
        $form = FormDefinition::factory()->named('onboarding_start', 'Starting an onboarding')->create();

        FormField::factory()->on($form)->at(1)->required()
            ->asking('first_name', 'First name')->limitedBy(['max_length' => 255])->create();

        FormField::factory()->on($form)->at(2)
            ->asking('last_name', 'Last name')->limitedBy(['max_length' => 255])->create();

        $this->contactQuestions($form, 3);

        FormField::factory()->on($form)->at(5)->required()
            ->asking('joining_date', 'Joining date', FormField::Date)->create();

        FormField::factory()->on($form)->at(6)->required()
            ->asking(ProcessCase::CandidateOffice, 'Office', FormField::OfficePicker)->create();

        FormField::factory()->on($form)->at(7)->required()
            ->asking('reports_to', 'Reports to', FormField::UserPicker)->create();

        $form->publish();

        return $form;
    }

    /**
     * What HR offers, typed afresh on every offer so a revised one can change either: the pay,
     * named as the hiring request names its budget so the offer's figure is the one read
     * after it, and the joining date, named as at the start so the latest one stands.
     */
    private function offerTermsForm(): FormDefinition
    {
        $form = FormDefinition::factory()->named('offer_terms', 'The offer')->create();

        FormField::factory()->on($form)->at(1)->required()
            ->asking('annual_ctc', 'Annual pay offered', FormField::Money)->create();

        FormField::factory()->on($form)->at(2)->required()
            ->asking('joining_date', 'Joining date', FormField::Date)->create();

        $form->publish();

        return $form;
    }

    /**
     * The candidate's email and phone shown back to them to correct, and their date of birth,
     * by the name the person's record keeps it under, so their account is made with it (P15).
     */
    private function candidateDetailsForm(): FormDefinition
    {
        $form = FormDefinition::factory()->named('candidate_details', 'Your details')->create();

        $this->contactQuestions($form, 1);

        FormField::factory()->on($form)->at(3)->required()
            ->asking(NewEmployee::DateOfBirth, 'Date of birth', FormField::Date)->create();

        // Their tax and bank numbers, under the names their record keeps them by (module 10
        // step 5). Somebody may have no PAN yet, and a first job has no UAN.
        FormField::factory()->on($form)->at(4)->asking('pan', 'PAN, if you have one')->create();

        FormField::factory()->on($form)->at(5)->required()->asking('bank_account', 'Bank account number')->create();

        FormField::factory()->on($form)->at(6)->required()->asking('ifsc', 'IFSC of your bank branch')->create();

        FormField::factory()->on($form)->at(7)
            ->asking('universal_account_number', 'UAN (provident fund), if you have one')->create();

        $form->publish();

        return $form;
    }

    /**
     * What a department has ready for somebody joining: the free equipment its role keeps, as
     * ticks set aside for them (module 10 step 6), and a note.
     */
    private function readyForm(string $key, string $label): FormDefinition
    {
        $form = FormDefinition::factory()->named($key, $label)->create();

        FormField::factory()->on($form)->at(1)
            ->asking('equipment', 'Equipment for them', FormField::Equipment)->create();

        FormField::factory()->on($form)->at(2)
            ->asking('notes', 'What is ready for them', FormField::Textarea)->limitedBy(['max_length' => 2000])->create();

        $form->publish();

        return $form;
    }

    /**
     * What HR types to create the account: the work email they will sign in with, left empty for
     * somebody who never signs in (module 10.2), and the code, which comes filled in from the
     * company's pattern.
     */
    private function newEmployeeForm(): FormDefinition
    {
        $form = FormDefinition::factory()->named('new_employee', 'The new employee')->create();

        FormField::factory()->on($form)->at(1)
            ->asking(NewEmployee::WorkEmail, 'Work email')->limitedBy(['max_length' => 255])->create();

        FormField::factory()->on($form)->at(2)
            ->asking(NewEmployee::EmployeeCode, 'Employee code')->limitedBy(['max_length' => 255])->create();

        $form->publish();

        return $form;
    }

    /**
     * The two the candidate's links read (P4). The phone is required; the email may be left
     * empty for a candidate with only a phone, whose links are filled in with them at HR's desk
     * (module 10.2, D5).
     */
    private function contactQuestions(FormDefinition $form, int $from): void
    {
        FormField::factory()->on($form)->at($from)
            ->asking('personal_email', 'Personal email')->limitedBy(['max_length' => 255])->create();

        FormField::factory()->on($form)->at($from + 1)->required()
            ->asking('personal_phone', 'Phone')->limitedBy(['max_length' => 30])->create();
    }

    /** One of the client's own designations, by the words on it. */
    private function designationCalled(string $name): int
    {
        return (int) Designation::query()->where('name', $name)->value('id');
    }

    /**
     * A second exit process built with the mistake the check at publishing now refuses,
     * and one case running on it.
     *
     * It is here because the failure that check prevents cannot be seen anywhere else.
     * The manager's sign-off waits on `amount_recovered`, and what finance is actually
     * asked is `recover_from_them` — one rename apart, which is how this happens. Nothing
     * errors: the engine looks for an answer that was never collected, finds none, decides
     * the step is not wanted, and the exit finishes with the manager never having been
     * asked. Every screen looks exactly as it does when the sign-off was given properly.
     *
     * Priya is the leaver and her manager is Chandni, who also holds finance. So one
     * person can clear the finance step and watch the exit end without the sign-off that
     * was hers to give.
     *
     * Version 2 is left as an unfinished draft carrying the same mistake, so the refusal
     * can be read as well as the failure it prevents:
     * `php artisan process:publish exit_with_the_mistake --tenant=meridian`.
     *
     * @param  array<string, User>  $people
     */
    private function theExitBuiltWithTheMistake(array $people): void
    {
        // The form the real exit already uses, rather than a second copy of it — making
        // another version of the same form would archive the one Meridian's live exit
        // points at.
        $finance = FormDefinition::query()
            ->where('key', 'finance_clearance')
            ->where('status', FormDefinition::Published)
            ->sole();

        $broken = ProcessTemplate::factory()
            ->named('exit_with_the_mistake', 'Exit (the mistake this check catches)')
            ->about('employee')->create();

        ProcessStep::factory()->of($broken)->at(1, 1)->named('Finance clearance')
            ->asking($finance)
            ->heldByTheRoleAnywhere('finance_head')->offering('approved', 'rejected')->dueIn(48)->create();

        ProcessStep::factory()->of($broken)->at(2, 2)->named('Manager sign-off')
            ->offering('approved')->dueIn(24)
            ->state([
                'assignee_rule' => ['kind' => 'reporting_manager'],
                'open_conditions' => [[[
                    'source' => 'payload', 'field' => 'amount_recovered', 'operator' => '>', 'value' => 0,
                ]]],
            ])->create();

        // Made live without going through the check, because the check is what this exists
        // to demonstrate and it refuses exactly this. It is also the honest state of any
        // client who published a process before the check was written.
        $broken->forceFill(['status' => ProcessTemplate::Published])->save();

        (new CaseEngine)->open($broken, $people['priya'], $people['chandni']);

        $broken->draftNextVersion();
    }
}
