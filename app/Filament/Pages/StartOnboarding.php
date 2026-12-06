<?php

namespace App\Filament\Pages;

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\Concerns\DrawsAStepsForm;
use App\Filament\Resources\Cases\CaseResource;
use App\Models\FormField;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Process\Onboarding;
use App\Process\StepForm;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

/**
 * Starting an onboarding for one candidate, from an approved hiring request's page (module
 * 10 step 2).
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

    public function mount(): void
    {
        $this->requestId = (int) request()->query('request');

        abort_unless((new Onboarding)->mayStart(auth()->user(), $this->theRequest()), 403);
        abort_if($this->firstStep() === null, 404);
    }

    /** Open the onboarding and send the candidate their link, as one press. */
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

        Notification::make()->success()
            ->title('Onboarding started for '.$case->candidateName().'.')
            ->body('A link to check their details is on its way to '.$case->whereToReachThem()['email'].'.')
            ->send();

        $this->redirect(CaseResource::getUrl('view', ['record' => $case]));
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
        ];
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
