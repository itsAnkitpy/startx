<?php

namespace App\Filament\Pages;

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\Concerns\DrawsAStepsForm;
use App\Models\FormField;
use App\Models\IssuedDocument;
use App\Models\ProcessCase;
use App\Process\AvailableStep;
use App\Process\CaseEngine;
use App\Process\DocumentLinks;
use App\Process\StepForm;
use App\Process\StepLink;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * The step's own questions, drawn for somebody with no account.
 *
 * Here beside the two screens that draw a step's form the same way, but not a page of the
 * panel: it has no sign-in and no menu, and the page a link opens draws it inside its own.
 *
 * **The token is checked at the start of every request this makes**, not only when the page
 * is opened. Livewire sends an answer, a chosen file and a pressed button to an address of
 * its own, which the route's check never sees. A link that has stopped working answers
 * nothing: no box is saved and no address to upload to is handed out, and the browser is
 * sent back to the link's own address, which says so and offers a new one.
 */
class AnswerThroughALink extends Component
{
    use DrawsAStepsForm;
    use WithFileUploads;

    /** Locked, or the browser could swap it for another once the check above has passed. */
    #[Locked]
    public string $token;

    /**
     * What has been typed so far, as `question => answer`. Checked here against the step's
     * own questions and again by the engine.
     *
     * @var array<string, mixed>
     */
    public array $answers = [];

    /** Why an offer is declined, on a step that answers a document (module 10 step 3, P6). */
    public string $reason = '';

    #[Locked]
    public bool $answered = false;

    private ?AvailableStep $waiting = null;

    /**
     * A candidate's email and phone shown back to be corrected, where the step asks either
     * (P4): the case's latest answer, the one their links go to. Nothing else is filled in,
     * so no answer anybody at the company gave reaches the person holding the link.
     */
    public function mount(): void
    {
        $asked = $this->questions()->pluck('key')->intersect(ProcessCase::ContactDetails);

        $this->answers = array_intersect_key($this->waiting()->case->answersSoFar(), $asked->flip()->all());
    }

    public function hydrate(): void
    {
        try {
            $this->waiting();
        } catch (ProcessRefused) {
            throw new HttpResponseException(new RedirectResponse(route('step-link', $this->token)));
        }
    }

    /**
     * Record the answer.
     *
     * The outcome is not trusted from the browser: the engine checks it against what the
     * step offers, and checks the token again under the case's lock.
     */
    public function answer(string $outcome): void
    {
        $this->resetErrorBag();

        $step = $this->waiting()->step;

        $this->checkedAgainstTheForm($step, 'answers', $outcome === 'approved');

        // Under its own box, in the engine's own words; the engine asks again.
        $declining = $outcome === 'sent_back' && $step->answers() !== null;

        if ($declining && mb_strlen(trim($this->reason)) < DocumentLinks::ReasonAtLeast) {
            $this->addError('reason', ProcessRefused::aDeclineNeedsAReason(
                strtolower(IssuedDocument::nameOf($step->answers())),
                DocumentLinks::ReasonAtLeast,
            )->getMessage());

            return;
        }

        try {
            (new CaseEngine)->decideThroughALink($this->token, $outcome, $this->answers, $declining ? $this->reason : null);
        } catch (ProcessRefused $refused) {
            $this->addError('refused', $refused->getMessage());

            return;
        }

        $this->answered = true;
    }

    /**
     * The questions being asked, read against what has been typed so far, because an answer
     * can hide or show a question below it.
     *
     * @return Collection<int, FormField>
     */
    private function questions(): Collection
    {
        return (new StepForm)->asking($this->waiting()->step, $this->answers);
    }

    /** The step this link answers, read once a request, or a refusal if it answers nothing now. */
    private function waiting(): AvailableStep
    {
        if ($this->waiting === null) {
            $links = new StepLink;

            $this->waiting = $links->stepItAnswers(
                $links->find($this->token) ?? throw ProcessRefused::thatLinkNoLongerOpens()
            );
        }

        return $this->waiting;
    }

    public function render(): View
    {
        $step = $this->waiting()->step;
        $shows = $step->answers();

        return view('step-link-form', $this->answered ? [] : [
            'case' => $this->waiting()->case,
            'step' => $step,
            'questions' => $this->questions(),
            // The one document the step shows, the latest of its kind, opened through this link.
            'document' => $shows === null ? null : $this->waiting()->case->issuedDocuments()
                ->where('kind', $shows)->reorder('id', 'desc')->first(),
        ]);
    }
}
