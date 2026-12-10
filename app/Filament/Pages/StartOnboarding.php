<?php

namespace App\Filament\Pages;

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\Concerns\DrawsAStepsForm;
use App\Filament\Resources\Cases\CaseResource;
use App\Models\FormField;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Process\CandidateSheet;
use App\Process\Onboarding;
use App\Process\StepForm;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Starting an onboarding for one candidate, from an approved hiring request's page (module
 * 10 step 2), or for every candidate in a file (step 7, {@see CandidateSheet}).
 *
 * The form is the onboarding's own first step, drawn by the partial the raise screen and
 * the queue draw with, under what the request asked for and how many of its positions have
 * been started. Not in the menu: the only way in is the request's page.
 *
 * Every check is {@see Onboarding::start()}'s, asked again on the press: opening the page
 * proves nothing about the press, and the browser may send one without it.
 */
class StartOnboarding extends Page
{
    use DrawsAStepsForm;
    use WithFileUploads;

    protected string $view = 'filament.pages.start-onboarding';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Start an onboarding';

    /** The hiring request, by id. Locked, so the browser cannot swap it once the page is open. */
    #[Locked]
    public int $requestId = 0;

    /**
     * What has been typed into the form, as `question => answer`, checked against the
     * onboarding's own questions here and again by the engine.
     *
     * @var array<string, mixed>
     */
    public array $answers = [];

    /**
     * The office, the manager and any other picker, chosen once for every candidate in the
     * file (P26), checked here and again on every line.
     *
     * @var array<string, mixed>
     */
    public array $forTheFile = [];

    /**
     * The file of candidates, in Livewire's holding area until the press. Untyped, because
     * Livewire writes the upload's name into it before the file.
     *
     * @var TemporaryUploadedFile|null
     */
    public $candidates = null;

    /**
     * What was wrong with the file's lines at the last upload, by the row Excel shows each on.
     *
     * @var array<int, list<string>>
     */
    public array $problems = [];

    public function mount(): void
    {
        $this->requestId = (int) request()->query('request');

        abort_unless((new Onboarding)->mayStart(auth()->user(), $this->theRequest()), 403);
        abort_if($this->firstStep() === null, 404);
    }

    /** Open the onboarding and send the candidate their link, or with no email have it waiting to be filled in with them, as one press. */
    public function start(): void
    {
        $first = $this->firstStep();

        if ($first === null) {
            Notification::make()->danger()->title(ProcessRefused::noOnboardingIsLive()->getMessage())->send();

            return;
        }

        $this->checkedAgainstTheForm($first, 'answers', true);

        try {
            $case = (new Onboarding)->start($this->theRequest(), auth()->user(), $this->answers);
        } catch (ProcessRefused $refused) {
            Notification::make()->danger()->title($refused->getMessage())->send();

            return;
        }

        $email = $case->whereToReachThem()['email'] ?? null;

        Notification::make()->success()
            ->title('Onboarding started for '.$case->candidateName().'.')
            ->body($email === null
                ? 'They have no email, so go through their details with them: press "Fill in with them" on the case.'
                : 'A link to check their details is on its way to '.$email.'.')
            ->send();

        $this->redirect(CaseResource::getUrl('view', ['record' => $case]));
    }

    /**
     * Start an onboarding for every good line of the file, or for none if they would pass the
     * positions, and list the lines that were not started.
     */
    public function startFromTheFile(): void
    {
        $this->problems = [];
        $first = $this->firstStep();

        if ($first === null) {
            Notification::make()->danger()->title(ProcessRefused::noOnboardingIsLive()->getMessage())->send();

            return;
        }

        $forms = new StepForm;
        $picked = $this->chosenForTheFile()->pluck('key')->all();

        $this->validate(
            [
                'candidates' => ['required', 'file', 'max:1024', 'mimes:csv,txt'],
                ...collect(Arr::only($forms->rules($first, $forms->answered($this->forTheFile)), $picked))
                    ->mapWithKeys(fn (mixed $rules, string $key): array => ['forTheFile.'.$key => $rules])
                    ->all(),
            ],
            ['candidates.mimes' => 'The file must be a CSV, saved from Excel as "CSV UTF-8".'],
            [
                'candidates' => 'file',
                ...collect($forms->labels($first))->mapWithKeys(fn (string $label, string $key): array => ['forTheFile.'.$key => $label])->all(),
            ],
        );

        try {
            $done = (new CandidateSheet)->start(
                $this->theRequest(),
                auth()->user(),
                $this->candidates->get(),
                Arr::only($forms->answered($this->forTheFile), $picked),
            );
        } catch (ProcessRefused $refused) {
            Notification::make()->danger()->title($refused->getMessage())->send();

            return;
        }

        $this->problems = $done['problems'];
        $this->reset('candidates');

        if ($done['refused'] !== null) {
            Notification::make()->danger()->title($done['refused'])->send();

            return;
        }

        $left = count($done['problems']);

        // Amber when every line was turned back, so a green tick never says nothing happened.
        Notification::make()->status($done['started'] === 0 ? 'warning' : 'success')
            ->title($done['started'].' '.($done['started'] === 1 ? 'onboarding' : 'onboardings').' started.')
            ->body($left === 0 ? 'Each candidate with an email is sent a link to check their details. The rest are filled in with them, from each case.' : $left.' '.($left === 1 ? 'line was' : 'lines were').' not, as listed under the upload.')
            ->send();
    }

    /** The example file: one column for each question a file answers. */
    public function exampleFile(): StreamedResponse
    {
        $first = $this->firstStep();

        abort_if($first === null, 404);

        $text = (new CandidateSheet)->example($first);

        return response()->streamDownload(function () use ($text): void {
            echo $text;
        }, 'candidates.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $onboarding = new Onboarding;
        $request = $this->theRequest();

        return [
            'request' => $request,
            'positions' => $onboarding->positions($request),
            'started' => $onboarding->startedFrom($request),
            'questions' => $this->questions(),
            'chosenForTheFile' => $this->chosenForTheFile(),
            'columns' => ($first = $this->firstStep()) === null ? [] : (new CandidateSheet)->columns($first)->pluck('label')->all(),
        ];
    }

    /**
     * The pickers asked once above the upload (P26), read against what has been chosen.
     *
     * @return Collection<int, FormField>
     */
    private function chosenForTheFile(): Collection
    {
        $first = $this->firstStep();

        return $first === null ? new Collection : (new StepForm)->asking($first, $this->forTheFile)
            ->filter(fn (FormField $field): bool => in_array($field->type, CandidateSheet::ChosenOnThePage, true))
            ->values();
    }

    /**
     * The questions being asked, read against what has been typed so far, because an answer
     * can hide or show a question below it.
     *
     * @return Collection<int, FormField>
     */
    private function questions(): Collection
    {
        $first = $this->firstStep();

        return $first === null ? new Collection : (new StepForm)->asking($first, $this->answers);
    }

    private function firstStep(): ?ProcessStep
    {
        return (new Onboarding)->process()?->steps->first();
    }

    /** Read through the company's own rows, so another company's request is not found. */
    private function theRequest(): ProcessCase
    {
        return ProcessCase::query()->with('template', 'liveSteps')->findOrFail($this->requestId);
    }
}
