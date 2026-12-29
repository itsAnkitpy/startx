<?php

namespace App\Filament\Resources\Processes\Pages;

use App\Exceptions\ProcessRefused;
use App\Filament\Resources\Processes\ProcessResource;
use App\Models\FormField;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\SettlementLine;
use App\Models\User;
use App\Process\AssigneeResolver;
use App\Process\ConditionBoxes;
use App\Process\DraftSteps;
use App\Process\NewEmployee;
use App\Process\ProcessInWords;
use App\Process\StepForm;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\Attributes\Locked;

/**
 * The steps of a draft: added, renamed, moved, deleted, and who does each, what they may answer,
 * how long they have (module 12 step 2), the questions they answer (step 3), and when a step opens
 * and a question is asked (step 4).
 *
 * Mistakes are allowed here and refused at "Make live", so somebody can stop halfway. What is
 * refused here is only what could not be put back: deleting a step or a question something needs,
 * and saving over a colleague. {@see DraftSteps} does both, and writes them.
 */
class EditProcess extends EditRecord
{
    protected static string $resource = ProcessResource::class;

    /** How many people one job names before it says how many more there are. */
    private const PeopleNamed = 5;

    /** How a question can be answered, in the words of the person choosing. */
    private const KindsOfAnswer = [
        FormField::Text => 'A few words',
        FormField::Textarea => 'A paragraph',
        FormField::Boolean => 'Yes or no',
        FormField::Date => 'A date',
        FormField::Number => 'A number',
        FormField::Money => 'An amount in rupees',
        FormField::Select => 'One choice from a list',
        FormField::Multiselect => 'Several choices from a list',
        FormField::File => 'A file',
        FormField::UserPicker => 'One of your employees',
        FormField::OrgUnitPicker => 'One of your departments',
        FormField::DesignationPicker => 'One of your designations',
        FormField::OfficePicker => 'One of your offices',
        FormField::Equipment => 'Free equipment to set aside',
    ];

    /** The kinds that show whoever answers a list of the company's own. */
    private const ShowsAList = [
        FormField::UserPicker => 'employees',
        FormField::OrgUnitPicker => 'departments',
        FormField::DesignationPicker => 'designations',
        FormField::OfficePicker => 'offices',
    ];

    /** What the draft held as this page opened. A save is refused once it holds anything else. */
    #[Locked]
    public string $openedOn = '';

    private ?DraftSteps $draftSteps = null;

    private ?AssigneeResolver $people = null;

    private ?ProcessInWords $words = null;

    /** @var array<int, array<string, mixed>>|null each stored step in words, by its id */
    private ?array $inWords = null;

    /** @var array<string, string>|null */
    private ?array $roles = null;

    /** @var array<string, string>|null */
    private ?array $colleagues = null;

    /** @var array<string, array<int, string>> the company's employees, departments, designations and offices, by the kind that picks one */
    private array $picks = [];

    /** @var array<string, int> which steps ran together before any was moved, by their key on the page */
    #[Locked]
    public array $together = [];

    /** @var array<string, int> the same as the last move left them, to tell a tick changed since by hand */
    #[Locked]
    public array $leftTogether = [];

    public function mount(int|string $record): void
    {
        parent::mount($record);

        // Only as it opens. Made live while somebody is typing, it is refused in words by the save.
        abort_unless($this->process()->status === ProcessTemplate::Draft, 404);

        $this->openedOn = $this->steps()->mark();
    }

    public function getTitle(): string
    {
        return "Edit \"{$this->process()->name}\"";
    }

    public function getSubheading(): string
    {
        return $this->process()->version === 1
            ? 'Nobody can start it until you make it live.'
            : 'This is a draft. The live version stays as it is until you make this one live, and anything already running stays on the version it started on.';
    }

    public function form(Schema $schema): Schema
    {
        $keepsTogether = fn (Action $action): Action => $action
            ->before($this->rememberWhichRunTogether(...))
            ->after($this->tickWhatStillRunsTogether(...));

        return $schema->columns(1)->components([
            Repeater::make('steps')
                ->label('Steps, in the order they run')
                ->addActionLabel('Add a step')
                ->addBetweenActionLabel('Add a step here')
                ->addBetweenAction(fn (Action $action): Action => $keepsTogether($action->visible()->iconButton()->icon(Heroicon::Plus)))
                ->defaultItems(0)
                ->collapsed()
                ->reorderableWithButtons()
                ->moveUpAction($keepsTogether)
                ->moveDownAction($keepsTogether)
                ->reorderAction($keepsTogether)
                ->deleteAction(fn (Action $action): Action => $this->refusingWhatIsNeeded(
                    $keepsTogether($action),
                    fn (array $row): string => ($row['name'] ?? null) ?: 'New step',
                    fn (array $row): array => ($stored = $this->steps()->stored($row['id'] ?? null)) === null ? [] : $this->steps()->whyItStays($stored, $this->rows()),
                    fn (array $row): ?string => ($stored = $this->steps()->stored($row['id'] ?? null)) === null ? null : $this->steps()->whatGoesWithTheStep($stored, $this->rows()),
                ))
                ->itemLabel(fn (array $state, int $index): string => ($index + 1).'. '
                    .(filled($state['name'] ?? null) ? $state['name'] : 'New step')
                    .($index > 0 && ($state['beside'] ?? false) ? ', at the same time as the step above' : ''))
                ->columns(2)
                ->schema([
                    Hidden::make('id'),

                    TextInput::make('name')
                        ->label('Name')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true),

                    Toggle::make('beside')
                        ->label('At the same time as the step above')
                        ->inline(false)
                        ->live()
                        ->hidden(fn (Toggle $component): bool => $this->isFirst($component)),

                    ...$this->onlyInSomeCases(
                        'opens',
                        'opens_if',
                        'When it opens',
                        fn (Get $get): ?string => $this->steps()->whyItAlwaysOpens($this->steps()->stored($get('id'))),
                        fn (Get $get): ?array => $this->steps()->stored($get('id'))?->open_conditions,
                    ),

                    $this->said('only_if', 'As it is now')
                        ->visible(fn (Get $get): bool => $get('opens') === ConditionBoxes::AsItIs),

                    ...$this->whoDoesIt(),

                    CheckboxList::make('besides')
                        ->label('Besides approving, they may')
                        ->options($this->whatElseTheyMayAnswer(...))
                        ->hidden(fn (Get $get): bool => $this->answersAreFixed($get('id')) || $this->steps()->mayAlsoOffer($this->steps()->stored($get('id')), $get('kind')) === [])
                        ->columnSpanFull(),

                    $this->said('may', 'What they may answer')
                        ->visible(fn (Get $get): bool => $this->answersAreFixed($get('id'))),

                    ...$this->howLongTheyHave(),

                    $this->whatItAsks(),

                    Section::make('What else it does')
                        ->description('You cannot change these here yet. They stay as they are.')
                        ->compact()
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => filled($this->inWords($get('id'))['does'] ?? null))
                        ->schema([$this->said('does', 'What it does by itself')->bulleted()]),
                ]),
        ]);
    }

    /** @return list<Component> */
    private function whoDoesIt(): array
    {
        $isFixed = fn (Get $get): bool => $this->steps()->itsPersonIsFixed($this->steps()->stored($get('id')));

        return [
            $this->said('who', 'Who does it')->visible($isFixed)->columnSpan(1),

            Select::make('kind')
                ->label('Who does it')
                ->options(fn (Get $get): array => $this->whoItCanBe($get('id'), 'assignee_rule'))
                ->required()
                ->validationMessages(['required' => 'Choose who does it.'])
                ->live()
                // An answer the new people cannot give would otherwise stay ticked out of sight.
                ->afterStateUpdated(fn (Get $get, Set $set) => $set('besides', array_values(array_intersect(
                    (array) $get('besides'),
                    $this->steps()->mayAlsoOffer($this->steps()->stored($get('id')), $get('kind')),
                ))))
                ->hidden($isFixed),

            ...$this->whichRoleOrPerson('', 'assignee_rule', $isFixed),
        ];
    }

    /**
     * The time limit, when they are chased, and who else gets a late step.
     *
     * @return list<Component>
     */
    private function howLongTheyHave(): array
    {
        $day = match ($this->process()->subject_kind) {
            'employee' => 'the last working day',
            'candidate' => 'the joining day',
            default => null,
        };
        $hasNoLimit = fn (Get $get): bool => blank($get('limit'));
        $staysWithThem = fn (Get $get): bool => $hasNoLimit($get) || $get('kind') === 'external';
        $againstADay = fn (Get $get): bool => in_array($get('limit_in'), [ProcessStep::BeforeTheDay, ProcessStep::AfterTheDay], true);

        return [
            TextInput::make('limit')
                ->label('Time limit')
                ->placeholder('None')
                ->integer()
                ->minValue(fn (Get $get): int => $againstADay($get) ? 0 : 1)
                ->maxValue(fn (Get $get): int => $get('limit_in') === 'hours' ? 365 * 24 : 365)
                ->helperText($day === null ? 'Counted on the working days of the office of whoever raises it. With no office on record for them, there is no limit.' : null)
                ->live(onBlur: true)
                // Its own row, whether or not a role or a person is asked for above it.
                ->columnStart(1),

            Select::make('limit_in')
                ->label('Counted in')
                ->options([
                    'days' => 'Working days from when it opens',
                    'hours' => 'Hours from when it opens, on working days only',
                    ...$day === null ? [] : [
                        ProcessStep::BeforeTheDay => "Working days before {$day}",
                        ProcessStep::AfterTheDay => "Working days after {$day}",
                    ],
                ])
                ->helperText(fn (Get $get): ?string => $againstADay($get) ? '0 is the day itself. If the step opens after that day, it is late at once.' : null)
                ->default('days')
                ->selectablePlaceholder(false)
                ->required()
                ->live()
                ->hidden($hasNoLimit),

            CheckboxList::make('chased')
                ->label('Remind them')
                ->options(fn (Get $get): array => $this->whenTheyAreChased($get('id')))
                ->default(fn (): array => $this->steps()->percentages(null))
                ->required()
                ->validationMessages(['required' => 'Choose at least one reminder.'])
                ->hidden($hasNoLimit),

            Select::make('late_kind')
                ->label('When it is late, also give it to')
                ->helperText('They can do it as well. It is not taken off anybody.')
                ->placeholder('Nobody else')
                ->options(fn (Get $get): array => $this->whoItCanBe($get('id'), 'escalate_to'))
                ->live()
                ->hidden($staysWithThem),

            ...$this->whichRoleOrPerson('late_', 'escalate_to', $staysWithThem),
        ];
    }

    /**
     * The role or the person, whichever the box above asks for, with who that is today.
     *
     * @param  callable(Get): bool  $isHidden
     * @return list<Component>
     */
    private function whichRoleOrPerson(string $box, string $rule, callable $isHidden): array
    {
        // Under or beside the box that asks for it, and never under the reminders.
        return array_map(fn (Select $select): Select => $select->columnStart(2), [
            Select::make("{$box}role")
                ->label('Which role')
                ->options(fn (Get $get): array => $this->withWhatIsStored($this->roles(), $get('id'), $rule, 'role', 'not a role any more'))
                ->helperText(fn (Get $get): ?string => $this->whoHoldsIt($get("{$box}role")))
                ->required()
                ->validationMessages(['required' => 'Choose a role.'])
                ->live()
                ->hidden(fn (Get $get): bool => $isHidden($get) || ! in_array($get("{$box}kind"), ['role_in_scope', 'role_global'], true)),

            Select::make("{$box}email")
                ->label('Which person')
                ->options(fn (Get $get): array => $this->withWhatIsStored($this->colleagues(), $get('id'), $rule, 'email', 'cannot sign in'))
                ->searchable()
                ->required()
                ->validationMessages(['required' => 'Choose a person.'])
                ->hidden(fn (Get $get): bool => $isHidden($get) || $get("{$box}kind") !== 'specific_user'),
        ]);
    }

    /** The questions this step asks, in the order whoever does it reads them. */
    private function whatItAsks(): Repeater
    {
        return Repeater::make('questions')
            ->label('What it asks')
            ->helperText($this->whoCanReadTheAnswers(...))
            ->addActionLabel('Add a question')
            ->defaultItems(0)
            ->collapsed(fn (?Schema $item): bool => filled($item?->getRawState()['id'] ?? null))
            ->reorderableWithButtons()
            ->deleteAction(fn (Action $action): Action => $this->refusingWhatIsNeeded(
                $action,
                fn (array $row): string => ($row['label'] ?? null) ?: 'New question',
                fn (array $row, Get $get): array => $this->aboutTheQuestion($row['id'] ?? null, $get('id'), $this->steps()->whyTheQuestionStays(...)) ?? [],
                fn (array $row, Get $get): ?string => $this->aboutTheQuestion($row['id'] ?? null, $get('id'), $this->steps()->whatGoesWithIt(...)),
            ))
            // Read as the page holds it: a box nobody may change is left out of the row's state.
            ->itemLabel(function (Schema $item): string {
                $row = $item->getRawState();

                return (($row['label'] ?? null) ?: 'New question').(($row['required'] ?? false) ? ' (must be answered)' : '');
            })
            ->columns(2)
            ->columnSpanFull()
            ->schema([
                Hidden::make('id'),
                // What its answers are read under, given now so that a condition can name it before the first save.
                Hidden::make('key')->default(fn (): string => DraftSteps::madeUpKey('q_')),

                TextInput::make('label')
                    ->label('Question')
                    ->required()
                    ->maxLength(255)
                    ->rule($this->noTwoAlike('Two questions on one step cannot have the same words.'))
                    // They head a column of the candidates' file, and a spreadsheet would run these.
                    ->notRegex('/^\s*[=+\-@]/')
                    ->validationMessages([
                        'required' => 'Write the question.',
                        'not_regex' => 'Start the question with a letter or a number.',
                    ])
                    ->live(onBlur: true)
                    ->columnSpanFull(),

                Select::make('type')
                    ->label('Answered with')
                    ->options(fn (Get $get): array => $this->howItCanBeAnswered($get('../../id'), $get('id')))
                    ->helperText(fn (Get $get): ?string => $this->storedQuestion($get) === null || $this->whatStartXUsesItFor($get) !== null
                        ? null : 'To change this, delete the question and add a new one.')
                    ->required()
                    ->validationMessages(['required' => 'Choose how it is answered.'])
                    ->live()
                    ->disabled(fn (Get $get): bool => $this->storedQuestion($get) !== null),

                Toggle::make('required')
                    ->label('Must be answered')
                    ->inline(false)
                    ->live()
                    ->helperText(fn (Get $get): ?string => $this->whyItMustBeAnswered($get))
                    ->disabled(fn (Get $get): bool => $this->whyItMustBeAnswered($get) !== null),

                TextEntry::make('warning')
                    ->hiddenLabel()
                    ->color('warning')
                    ->state(fn (Get $get): string => 'Anybody holding the link could read your whole list of '.(self::ShowsAList[$get('type')] ?? 'employees')
                        .'. Ask for it in words instead. This cannot be made live as it is.')
                    ->visible(fn (Get $get): bool => $get('../../kind') === 'external' && isset(self::ShowsAList[$get('type')]))
                    ->columnSpanFull(),

                $this->limit('max_length', 'Longest answer, in letters')
                    ->integer()
                    ->minValue(1)
                    ->maxValue($this->longest(...))
                    ->placeholder(fn (Get $get): string => (string) $this->longest($get)),

                $this->limit('min', 'Smallest allowed')
                    ->numeric()
                    ->minValue(fn (Get $get): ?int => $get('type') === FormField::Money ? 0 : null)
                    ->placeholder(fn (Get $get): string => $get('type') === FormField::Money ? '0' : 'Any'),

                $this->limit('max', 'Largest allowed')
                    ->numeric()
                    ->minValue(fn (Get $get): mixed => is_numeric($get('min')) ? $get('min') : ($get('type') === FormField::Money ? 0 : null))
                    ->validationMessages(['min' => 'This cannot be less than the smallest allowed.'])
                    ->placeholder('Any'),

                Select::make('settles_as')
                    ->label('On their settlement')
                    ->placeholder('Nothing')
                    ->options(fn (Get $get): array => array_filter([
                        SettlementLine::Recovery => 'Taken from what they are paid',
                        // Nobody leaving says through their own link what the company owes them.
                        SettlementLine::Payable => $get('../../kind') === 'external' && $this->storedQuestion($get)?->settles_as !== SettlementLine::Payable
                            ? null : 'Added to what they are paid',
                    ]))
                    ->validationMessages(['in' => 'The person leaving cannot say what they are owed. Choose something else here, or give the step to somebody else.'])
                    ->visible(fn (Get $get): bool => $this->process()->subject_kind === 'employee' && $get('type') === FormField::Money),

                Repeater::make('choices')
                    ->label('Choices')
                    ->addActionLabel('Add a choice')
                    ->defaultItems(0)
                    ->reorderableWithButtons()
                    ->compact()
                    ->table([TableColumn::make('Choice')])
                    ->addable(fn (Get $get): bool => ! $this->itsChoicesAreFixed($get))
                    ->helperText(fn (Get $get): ?string => $this->itsChoicesAreFixed($get)
                        ? 'StartX keeps this on the employee\'s record, so you can reword or delete these but not add to them.' : null)
                    ->deleteAction(fn (Action $action): Action => $this->refusingWhatIsNeeded(
                        $action,
                        fn (array $row): string => ($row['label'] ?? null) ?: 'New choice',
                        fn (array $row, Get $get): array => blank($row['value'] ?? null) ? [] : $this->aboutTheQuestion(
                            $get('id'),
                            $get('../../id'),
                            fn (mixed ...$about): array => $this->steps()->whyTheChoiceStays((string) $row['value'], ...$about),
                        ) ?? [],
                        fn (array $row, Get $get): ?string => $this->itsChoicesAreFixed($get) ? 'Once this is live, only "Reset" brings it back.' : null,
                    ))
                    ->schema([
                        Hidden::make('value')->default(fn (): string => DraftSteps::madeUpKey()),
                        TextInput::make('label')
                            ->label('Choice')
                            ->required()
                            ->maxLength(255)
                            ->rule($this->noTwoAlike('Two choices cannot have the same words.')),
                    ])
                    ->visible(fn (Get $get): bool => in_array($get('type'), FormField::TypesWithChoices, true))
                    ->columnSpanFull(),

                ...$this->onlyInSomeCases(
                    'asked',
                    'asked_if',
                    'When it is asked',
                    fn (Get $get): ?string => ($why = $this->whyItMustBeAnswered($get)) === null ? null : "It has to be asked every time. {$why}",
                    fn (Get $get): ?array => $this->storedQuestion($get)?->visible_if,
                ),

                TextEntry::make('asked_only_if')
                    ->label('As it is now')
                    ->state(fn (Get $get): ?string => $this->askedOnlyIf($get))
                    ->visible(fn (Get $get): bool => $get('asked') === ConditionBoxes::AsItIs)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * When a step opens, or a question is asked: always, or only in the cases its lines say.
     *
     * Not shown where there is nothing yet to look at, such as on the first question of a step. One
     * stored with a condition always shows it, or taking the condition off would not be saved.
     *
     * @param  callable(Get): ?string  $whyAlways  the reason it cannot depend on anything, or null
     * @param  callable(Get): ?array  $stored  the condition as it was stored
     * @return list<Component>
     */
    private function onlyInSomeCases(string $choice, string $lines, string $label, callable $whyAlways, callable $stored): array
    {
        $isOffered = fn (Component $component, Get $get): bool => $get($choice) !== ConditionBoxes::Always
            || filled($stored($get))
            || collect($this->whatItCanLookAt($component))->whereNull('why_not')->isNotEmpty();
        $isLocked = fn (Get $get): bool => $whyAlways($get) !== null && blank($stored($get));

        return [
            Select::make($choice)
                ->label($label)
                ->options(fn (Get $get): array => array_filter([
                    ConditionBoxes::Always => 'Always',
                    ConditionBoxes::All => $isLocked($get) ? null : 'Only if all of these are true',
                    ConditionBoxes::Any => $isLocked($get) ? null : 'Only if any of these is true',
                    ConditionBoxes::AsItIs => $get($choice) === ConditionBoxes::AsItIs ? 'As it is now' : null,
                ]))
                ->helperText($whyAlways)
                ->default(ConditionBoxes::Always)
                ->selectablePlaceholder(false)
                ->live()
                ->disabled($isLocked)
                ->visible($isOffered)
                ->columnSpanFull(),

            Repeater::make($lines)
                ->hiddenLabel()
                ->addActionLabel('Add another')
                ->defaultItems(1)
                ->minItems(1)
                ->deletable(fn (Repeater $component): bool => count($component->getRawState()) > 1)
                ->reorderable(false)
                ->table([
                    TableColumn::make('What to look at')->width('40%')->verticallyAlignStart(),
                    TableColumn::make('How it compares')->width('20%')->verticallyAlignStart(),
                    TableColumn::make('With what')->verticallyAlignStart(),
                ])
                ->schema([
                    Select::make('about')
                        ->label('What to look at')
                        ->options($this->whatItCanLookAtInWords(...))
                        // Under the box: closed, a drop-down cuts a long line short and loses its heading.
                        ->helperText(function (Select $component, ?string $state): ?string {
                            $found = $this->whatItCanLookAt($component)[$state] ?? null;

                            return match (true) {
                                $found === null => null,
                                $found['why_not'] !== null => ucfirst($found['why_not']).'.',
                                str_starts_with($state, 'subject.') => 'As it stood when the exit started.',
                                str_starts_with($state, 'payload.') && ! str_contains($component->getStatePath(), '.questions.') => "Asked on \"{$found['in']}\".",
                                default => null,
                            };
                        })
                        ->required()
                        ->validationMessages(['required' => 'Choose what to look at.', 'in' => 'Choose what to look at.'])
                        ->live()
                        // The boxes beside it were about something else.
                        ->afterStateUpdated(function (Select $component, Set $set, ?string $state): void {
                            foreach (['how' => array_key_first($this->howItCanCompare($component, $state)), ...Arr::except(ConditionBoxes::BlankLine, ['about', 'how'])] as $box => $blank) {
                                $set($box, $blank);
                            }
                        }),

                    Select::make('how')
                        ->label('How it compares')
                        ->options(fn (Select $component, Get $get): array => $this->howItCanCompare($component, $get('about')))
                        ->selectablePlaceholder(false)
                        ->required()
                        ->validationMessages(['required' => 'Choose how it compares.', 'in' => 'Choose how it compares.'])
                        ->live(),

                    Group::make([
                        Select::make('against')
                            ->label('An amount or a setting')
                            ->options(fn (Component $component, Get $get): array => [
                                ConditionBoxes::Typed => 'This amount',
                                ...ConditionBoxes::settings($this->kindLookedAt($component, $get)),
                            ])
                            ->default(ConditionBoxes::Typed)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->live()
                            ->visible(fn (Component $component, Get $get): bool => $this->theOtherSide($component, $get) === 'number' && $this->canBeASetting($component, $get)),

                        TextInput::make('number')
                            ->label('Number')
                            ->numeric()
                            ->required()
                            ->validationMessages(['required' => 'Write a number.'])
                            ->visible(fn (Component $component, Get $get): bool => $this->theOtherSide($component, $get) === 'number'
                                && ($get('against') === ConditionBoxes::Typed || ! $this->canBeASetting($component, $get))),

                        $this->pick('one'),
                        $this->pick('several')->multiple(),
                    ]),
                ])
                ->visible(fn (Component $component, Get $get): bool => in_array($get($choice), [ConditionBoxes::All, ConditionBoxes::Any], true) && $isOffered($component, $get))
                ->columnSpanFull(),
        ];
    }

    /** The answer or answers a line compares with, picked from the list the question itself offers. */
    private function pick(string $box): Select
    {
        return Select::make($box)
            ->label($box === 'one' ? 'Answer' : 'Answers')
            ->options(fn (Select $component, Get $get): array => $this->whatCanBePicked($component, $get))
            ->helperText(fn (Component $component, Get $get): ?string => $this->kindLookedAt($component, $get) === FormField::OrgUnitPicker
                ? 'Only the departments chosen here, not the ones under them.' : null)
            ->searchable(fn (Component $component, Get $get): bool => $box === 'several' || $this->kindLookedAt($component, $get) === FormField::UserPicker)
            ->required()
            ->validationMessages(['required' => 'Choose an answer.', 'in' => 'Choose an answer.'])
            ->visible(fn (Component $component, Get $get): bool => $this->theOtherSide($component, $get) === $box);
    }

    /**
     * Everything the lines of this step or question may look at, by the name a line keeps it
     * under. A step looks at answers given on the steps that run before it, and on an exit at the
     * person and how they are leaving. A question looks at the ones above it on its own step.
     *
     * One asked too late or on two steps is here with the reason, because a line may name it
     * already: moving a step down must not stop the draft from being saved. "Make live" refuses it.
     *
     * @return array<string, array{label: string, type: string|null, choices: array<string, string>, in: string, why_not: string|null}>
     */
    private function whatItCanLookAt(Component $box): array
    {
        [, , $ofStep, $isIn, $ofQuestion] = [...explode('.', $box->getStatePath()), null, null];
        $ofQuestion = $isIn === 'questions' ? $ofQuestion : null;
        $together = $this->whichRunTogether();
        $rows = $ofQuestion === null ? $this->rows() : [$ofStep => $this->rows()[$ofStep]];
        $found = [];
        $isAbove = true;

        foreach ($rows as $key => $step) {
            foreach ($step['questions'] ?? [] as $at => $question) {
                $isAbove = $isAbove && $at !== $ofQuestion;
                $about = 'payload.'.($question['key'] ?? '');

                if ($at === $ofQuestion || blank($question['type'] ?? null) || blank($question['key'] ?? null)) {
                    continue;
                }

                $found[$about] = [
                    'label' => ($question['label'] ?? null) ?: 'New question',
                    'type' => $question['type'],
                    'choices' => array_column($question['choices'] ?? [], 'label', 'value'),
                    'in' => ($step['name'] ?? null) ?: 'New step',
                    'why_not' => match (true) {
                        isset($found[$about]) => 'asked on two steps',
                        $ofQuestion !== null => $isAbove ? null : 'not above this question any more',
                        default => $together[$key] < $together[$ofStep] ? null : 'not asked before this step any more',
                    },
                ];
            }
        }

        if ($ofQuestion === null && $this->process()->subject_kind === 'employee') {
            foreach (ConditionBoxes::facts() as $about => $label) {
                $found[$about] = ['label' => $label, 'type' => null, 'choices' => [], 'in' => 'The person leaving', 'why_not' => null];
            }
        }

        return $found;
    }

    /** @return array<string, string|array<string, string>> under the step that asks each, or in one list for a question */
    private function whatItCanLookAtInWords(Select $component): array
    {
        $now = $component->getRawState();
        $words = [];

        foreach ($this->whatItCanLookAt($component) as $about => $found) {
            if ($found['why_not'] === null || $about === $now) {
                $words[$found['in']][$about] = $found['label'];
            }
        }

        return str_contains($component->getStatePath(), '.questions.') ? array_merge(...array_values($words)) : $words;
    }

    /** @return array<string, string> */
    private function howItCanCompare(Component $box, ?string $about): array
    {
        return ConditionBoxes::ways($about, ConditionBoxes::kindOf($about, $this->typesLookedAt($box)));
    }

    private function kindLookedAt(Component $box, Get $get): ?string
    {
        return ConditionBoxes::kindOf($get('about'), $this->typesLookedAt($box));
    }

    /** @return array<string, string> the kind of each question a line can look at, by its key */
    private function typesLookedAt(Component $box): array
    {
        return collect($this->whatItCanLookAt($box))
            ->mapWithKeys(fn (array $found, string $about): array => [str($about)->after('payload.')->toString() => $found['type']])
            ->filter()
            ->all();
    }

    private function theOtherSide(Component $box, Get $get): ?string
    {
        return ConditionBoxes::box($this->kindLookedAt($box, $get), $get('how'));
    }

    /** Only a step can wait on a setting: a question compares with nothing outside its own step. */
    private function canBeASetting(Component $box, Get $get): bool
    {
        return ! str_contains($box->getStatePath(), '.questions.') && ConditionBoxes::settings($this->kindLookedAt($box, $get)) !== [];
    }

    /**
     * The answers a line can compare with. One already picked that is on the list no more, such as
     * a designation retired since, is kept on it by name.
     *
     * @return array<int|string, string>
     */
    private function whatCanBePicked(Select $component, Get $get): array
    {
        $kind = $this->kindLookedAt($component, $get);

        if ($kind === ConditionBoxes::WayOfLeaving) {
            return ProcessCase::WaysEmploymentEnds;
        }

        if ($kind === FormField::Select) {
            return $this->whatItCanLookAt($component)[$get('about')]['choices'] ?? [];
        }

        $question = new FormField(['type' => (string) $kind]);
        $picks = $this->picks[$kind] ??= (new StepForm)->optionsFor($question);

        foreach (Arr::wrap($component->getRawState()) as $picked) {
            if (! isset($picks[$picked]) && ($name = (new StepForm)->nameOfThePicked($question, $picked)) !== null) {
                $picks[$picked] = "{$name} (not in use any more)";
            }
        }

        return $picks;
    }

    /** A limit on the answer, offered on the kinds of question that can have it. */
    private function limit(string $limit, string $label): TextInput
    {
        return TextInput::make($limit)
            ->label($label)
            ->visible(fn (Get $get): bool => in_array($limit, DraftSteps::Limits[$get('type')] ?? [], true));
    }

    /**
     * Refuses the words of another row beside it. Capitals and spaces at the ends do not tell two
     * apart: the save trims them, and the candidates' file finds its columns without capitals.
     */
    private function noTwoAlike(string $said): Closure
    {
        $plain = fn (mixed $words): string => is_string($words) ? mb_strtolower(trim($words)) : '';

        return fn (TextInput $component): Closure => function (string $attribute, mixed $value, Closure $fail) use ($component, $plain, $said): void {
            $alike = array_filter($component->getParentRepeater()->getRawState(), fn (array $row): bool => $plain($row['label'] ?? null) === $plain($value));

            if (count($alike) > 1) {
                $fail($said);
            }
        };
    }

    private function longest(Get $get): int
    {
        return $get('type') === FormField::Textarea ? StepForm::DefaultParagraphLength : StepForm::DefaultTextLength;
    }

    /**
     * The kinds of answer this step can ask for. Equipment is set aside for somebody joining, so
     * only an onboarding asks for it.
     *
     * @return array<string, string>
     */
    private function howItCanBeAnswered(int|string|null $step, int|string|null $question): array
    {
        $stored = $this->steps()->storedQuestion($this->steps()->stored($step), $question);

        return $this->process()->subject_kind === 'candidate' || $stored?->type === FormField::Equipment
            ? self::KindsOfAnswer
            : Arr::except(self::KindsOfAnswer, FormField::Equipment);
    }

    /**
     * Who reads what is typed here, said under every step's questions because no answer can be
     * kept to one team (proposal 4).
     */
    private function whoCanReadTheAnswers(Get $get): ?string
    {
        $questions = collect($get('questions'));

        if ($questions->isEmpty()) {
            return null;
        }

        $about = $this->process()->subject_kind;
        $case = match ($about) {
            'employee' => 'exit',
            'candidate' => 'onboarding',
            default => 'request',
        };

        $said = match (true) {
            ! $this->steps()->startsIt($this->steps()->stored($get('id'))) => 'Whoever answers this step sees these answers until it is done. After that they are shown only where StartX uses them, such as '
                .match ($about) {
                    'employee' => 'on the settlement.',
                    'candidate' => 'in a letter or on the employee\'s record.',
                    default => 'to decide which step opens next.',
                },
            $about === 'candidate' => 'Everybody who does a later step of the onboarding can read these answers.',
            default => 'Everybody who does a later step of the request, or of an onboarding started from it, can read these answers. The first two short ones name it in lists, emails and posts to your channels.',
        };

        return $said.($questions->contains('type', FormField::File) ? " Anybody with a step on the same {$case} can open the files." : '');
    }

    /** The stored question a box belongs to, or null on one not saved yet. */
    private function storedQuestion(Get $get): ?FormField
    {
        return $this->steps()->storedQuestion($this->steps()->stored($get('../../id')), $get('id'));
    }

    private function askedOnlyIf(Get $get): ?string
    {
        $stored = $this->storedQuestion($get);

        return $stored === null ? null : (($said = $this->words()->askedOnlyIf($stored)) === null ? null : ucfirst($said).'.');
    }

    private function whatStartXUsesItFor(Get $get): ?string
    {
        return $this->aboutTheQuestion($get('id'), $get('../../id'), fn (FormField $question, ProcessStep $step): ?string => $this->steps()->whatStartXUsesItFor($step, $question));
    }

    /** Null where whether it must be answered is the company's to say, as it is of an address for somebody who never signs in. */
    private function whyItMustBeAnswered(Get $get): ?string
    {
        $stored = $this->storedQuestion($get);

        return $stored?->required && $stored->key !== NewEmployee::WorkEmail ? $this->whatStartXUsesItFor($get) : null;
    }

    private function itsChoicesAreFixed(Get $get): bool
    {
        return $this->storedQuestion($get)?->key === NewEmployee::EmploymentType;
    }

    /**
     * Ask something about a stored question with every box as it stands. Null for one not saved
     * yet, which nothing can need.
     */
    private function aboutTheQuestion(int|string|null $question, int|string|null $step, callable $ask): mixed
    {
        $step = $this->steps()->stored($step);
        $question = $this->steps()->storedQuestion($step, $question);

        return $question === null ? null : $ask($question, $step, $this->rows());
    }

    /**
     * The ways of finding somebody that can answer on this step, in the words of this process.
     *
     * @return array<string, string>
     */
    private function whoItCanBe(int|string|null $id, string $rule): array
    {
        $stored = $this->steps()->stored($id);
        $about = $this->process()->subject_kind;
        $isLate = $rule === 'escalate_to';

        $ways = [
            'reporting_manager' => match ($about) {
                'employee' => 'Their manager',
                'candidate' => 'The manager they will report to',
                default => null,
            },
            'role_in_scope' => match ($about) {
                'employee' => 'A role, for their part of the company',
                'candidate' => 'A role, for the department they are joining',
                default => 'A role, for the department asking',
            },
            'role_global' => 'Anybody with a role',
            'specific_user' => 'One person',
            'initiators_manager' => 'The manager of whoever started it',
            'external' => match (true) {
                $isLate || $stored?->createsThePerson() || filled($stored?->issues()) => null,
                $about === 'employee' => 'The person leaving, through a link with no sign-in',
                $about === 'candidate' => 'The candidate, through a link with no sign-in',
                default => null,
            },
        ];

        // Who may raise a request is asked before there is one, so nothing else could answer.
        if (! $isLate && $this->steps()->startsIt($stored)) {
            $ways = array_intersect_key($ways, ['role_global' => true, 'specific_user' => true]);
        }

        $ways = array_filter($ways);
        $now = $stored?->{$rule}['kind'] ?? null;

        // One written by an import and not offered here is still said, and saved as it was.
        return $now === null || isset($ways[$now]) ? $ways : [...$ways, $now => $isLate ? 'As it is now' : $this->inWords($id)['who']];
    }

    /** @return array<string, string> */
    private function whatElseTheyMayAnswer(Get $get): array
    {
        $stored = $this->steps()->stored($get('id'));

        return array_intersect_key([
            'rejected' => match ($this->process()->subject_kind) {
                'employee' => 'Reject, which ends the whole exit',
                'candidate' => 'Reject, which ends the whole onboarding',
                default => 'Reject, which ends the whole request',
            },
            'held' => 'Put it on hold, with a reason',
            'sent_back' => $stored?->sendsBackTo() === null
                ? 'Send it back to an earlier step they choose, with a reason'
                : 'Send it back to "'.$this->process()->steps->firstWhere('sequence', $stored->sendsBackTo())?->name.'", with a reason',
        ], array_flip($this->steps()->mayAlsoOffer($stored, $get('kind'))));
    }

    /**
     * Plain phrases, never a fraction (module 06). One an import wrote is kept on the list.
     *
     * @return array<string, string>
     */
    private function whenTheyAreChased(int|string|null $id): array
    {
        $phrases = [
            '25' => 'A quarter of the way to the time limit',
            '50' => 'Halfway to the time limit',
            '75' => 'Three quarters of the way to the time limit',
        ];

        foreach ($this->steps()->percentages($this->steps()->stored($id)) as $part) {
            $phrases[$part] ??= "{$part}% of the way to the time limit";
        }

        ksort($phrases);

        return $phrases;
    }

    /** Who a role would bring in today, across the whole company. */
    private function whoHoldsIt(?string $role): ?string
    {
        if (blank($role)) {
            return null;
        }

        $this->people ??= new AssigneeResolver;
        $names = $this->people->whoHoldsTheRole($role)->map(fn (User $person): string => $person->name);
        $more = $names->count() - self::PeopleNamed;

        return match (true) {
            $names->isEmpty() => 'Nobody holds it today. Give it to somebody before you make this live.',
            $more > 0 => 'Today: '.$names->take(self::PeopleNamed)->join(', ')." and {$more} more.",
            default => 'Today: '.$names->join(', ', ' and ').'.',
        };
    }

    /**
     * The choices, with the stored one added when it is no longer among them, so that a role
     * deleted or a person who has left does not stop every other change from being saved.
     *
     * @param  array<string, string>  $choices
     * @return array<string, string>
     */
    private function withWhatIsStored(array $choices, int|string|null $id, string $rule, string $part, string $why): array
    {
        $now = $this->steps()->stored($id)?->{$rule}[$part] ?? null;

        return $now === null || isset($choices[$now]) ? $choices : [...$choices, $now => "{$now} ({$why})"];
    }

    /** @return array<string, string> */
    private function roles(): array
    {
        return $this->roles ??= Role::query()->orderBy('name')->pluck('name', 'key')->all();
    }

    /** @return array<string, string> everybody who can sign in, by the address a step names them by */
    private function colleagues(): array
    {
        return $this->colleagues ??= User::query()->where('active', true)->whereNotNull('work_email')->orderBy('first_name')->get()
            ->mapWithKeys(fn (User $person): array => [$person->work_email => "{$person->name} ({$person->work_email})"])
            ->all();
    }

    /** One part of the stored step in words, for what this page has no box for. */
    private function said(string $part, string $label): TextEntry
    {
        return TextEntry::make("said_{$part}")
            ->label($label)
            ->state(fn (Get $get): mixed => $this->inWords($get('id'))[$part] ?? null)
            ->hidden(fn (Get $get): bool => blank($this->inWords($get('id'))[$part] ?? null))
            ->columnSpanFull();
    }

    /** @return array<string, mixed> empty for a step not saved yet */
    private function inWords(int|string|null $id): array
    {
        $this->inWords ??= array_combine($this->process()->steps->modelKeys(), $this->words()->steps());

        return $this->inWords[(int) $id] ?? [];
    }

    private function words(): ProcessInWords
    {
        return $this->words ??= new ProcessInWords($this->process());
    }

    private function answersAreFixed(int|string|null $id): bool
    {
        return $this->steps()->itsAnswersAreFixed($this->steps()->stored($id));
    }

    private function isFirst(Component $component): bool
    {
        return str_ends_with($component->getContainer()->getStatePath(), '.'.array_key_first($this->rows()));
    }

    /**
     * Asked before a step, a question or a choice goes, and refused with the reason where StartX
     * or something else needs it.
     *
     * @param  callable(array<string, mixed>): string  $named  what the row being deleted is called
     * @param  callable(array<string, mixed>, Get): list<string>  $whyNot
     * @param  (callable(array<string, mixed>, Get): ?string)|null  $alsoGone  what else goes with it
     */
    private function refusingWhatIsNeeded(Action $action, callable $named, callable $whyNot, ?callable $alsoGone = null): Action
    {
        $row = fn (array $arguments, Repeater $component): array => $component->getRawState()[$arguments['item']] ?? [];
        $name = fn (array $arguments, Repeater $component): string => '"'.$named($row($arguments, $component)).'"';
        $why = fn (array $arguments, Repeater $component): array => $whyNot($row($arguments, $component), $component->makeGetUtility());

        return $action
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments, Repeater $component): string => $why($arguments, $component) === []
                ? "Delete {$name($arguments, $component)}"
                : "{$name($arguments, $component)} cannot be deleted")
            ->modalDescription(fn (array $arguments, Repeater $component): string => implode(' ', $why($arguments, $component))
                ?: trim(($alsoGone === null ? '' : $alsoGone($row($arguments, $component), $component->makeGetUtility())).' Nothing is deleted until you save the draft. Anything already running stays as it is.'))
            ->modalSubmitActionLabel('Delete it')
            ->modalSubmitAction(fn (Action $action, array $arguments, Repeater $component): Action|false => $why($arguments, $component) === [] ? $action : false)
            ->modalCancelActionLabel(fn (array $arguments, Repeater $component): string => $why($arguments, $component) === [] ? 'Cancel' : 'Close')
            ->before(function (Action $action, array $arguments, Repeater $component) use ($why): void {
                if ($why($arguments, $component) !== []) {
                    $action->halt();
                }

                $this->rememberWhichRunTogether();
            });
    }

    /**
     * The steps running side by side, as the ticks say it now.
     *
     * @return array<string, int>
     */
    private function whichRunTogether(): array
    {
        $group = 0;
        $together = [];

        foreach ($this->rows() as $key => $row) {
            $group += $together !== [] && ($row['beside'] ?? false) ? 0 : 1;
            $together[$key] = $group;
        }

        return $together;
    }

    /**
     * Asked before each move. Pressing an arrow six times is six moves, and one step passing
     * through six clearances must leave them side by side, so what the first press found is
     * kept until somebody changes a tick or adds a step in between.
     */
    private function rememberWhichRunTogether(): void
    {
        $now = $this->whichRunTogether();

        if ($now !== $this->leftTogether) {
            $this->together = $now;
        }
    }

    /**
     * A tick says "the same time as the step above", and moving a step changes what is above.
     * So after a move each tick is set again from who ran together before it: dragging IT above
     * Admin leaves all six clearances side by side. A step added between two of them joins them.
     */
    private function tickWhatStillRunsTogether(): void
    {
        $keys = array_keys($this->rows());

        foreach ($keys as $at => $key) {
            $above = $at === 0 ? null : $this->together[$keys[$at - 1]];

            $this->together[$key] ??= $above !== null && $above === ($this->together[$keys[$at + 1] ?? ''] ?? null)
                ? $above
                : max([0, ...$this->together]) + 1;

            $this->data['steps'][$key]['beside'] = $this->together[$key] === $above;
        }

        $this->leftTogether = $this->whichRunTogether();
    }

    /**
     * Where every row of a list changed at once, Livewire sends the list as one change and no box in
     * it hears of its own. So each box that changed is told, or it would not clear those beside it.
     */
    public function updatedInteractsWithSchemas(string $statePath): void
    {
        parent::updatedInteractsWithSchemas($statePath);

        $was = Arr::dot(Arr::wrap($this->getOldSchemaState($statePath)));

        foreach (is_array($now = data_get($this, $statePath)) ? Arr::dot($now) : [] as $box => $value) {
            if ($value !== ($was[$box] ?? null)) {
                parent::updatedInteractsWithSchemas("{$statePath}.{$box}");
            }
        }
    }

    /** @return array<string, array<string, mixed>> what is in the boxes, by each step's key on the page */
    private function rows(): array
    {
        return $this->data['steps'] ?? [];
    }

    /**
     * Only the steps, so nothing else on the row reaches the browser.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return ['steps' => $this->steps()->rows()];
    }

    /**
     * Asked before the boxes are checked as well as in the save. Once a colleague has saved, the
     * steps this page opened are gone, and boxes nobody touched would be called wrong instead. So
     * would the box that looks at a question a browser left out.
     */
    protected function beforeValidate(): void
    {
        $this->orSayWhyNot(function (): void {
            $this->steps()->refuseIfChangedSince($this->openedOn);
            $this->steps()->refuseLosingWhatIsNeeded($this->rows());
        });
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $this->orSayWhyNot(fn () => $this->steps()->save($data['steps'] ?? [], $this->openedOn, auth()->user()));

        return $record;
    }

    private function orSayWhyNot(callable $act): void
    {
        try {
            $act();
        } catch (ProcessRefused $refused) {
            Notification::make()->danger()->persistent()->title('The draft was not saved')->body($refused->getMessage())->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }
    }

    protected function getSavedNotificationTitle(): string
    {
        return 'Draft saved. It is not live yet.';
    }

    /** Its own page, where it is read back in words and made live. */
    protected function getRedirectUrl(): string
    {
        return ProcessResource::getUrl('view', ['record' => $this->process()]);
    }

    private function steps(): DraftSteps
    {
        return $this->draftSteps ??= new DraftSteps($this->process());
    }

    private function process(): ProcessTemplate
    {
        /** @var ProcessTemplate $process */
        $process = $this->getRecord();

        return $process;
    }
}
