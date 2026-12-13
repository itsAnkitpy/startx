{{--
    The step's own questions on the page a link opens, drawn by the same partial the queue
    draws a clearance with, and the page that thanks somebody once they have answered.
--}}
<div>
    @if ($answered)
        <h1>Thank you — your answer is recorded</h1>

        <p>
            There is nothing else for you to do. The company can see your answer and will carry on
            from here. This link has now been used and will not open again.
        </p>
    @else
        <h1>{{ $step->nameForTheirLink() }}</h1>

        <p>
            {{ $case->tenant->name }} has asked you to answer this
            @if ($case->subject)
                as part of {{ $case->subject->name }}'s {{ strtolower($case->template->name) }}.
            @else
                as part of {{ strtolower($case->template->name) }}.
            @endif
        </p>

        {{-- What the engine would not accept, in its own words. A question left empty or
             answered wrongly is refused under its own box instead. --}}
        @error('refused')
            <p class="sx-refused" role="alert">{{ $message }}</p>
        @enderror

        {{-- The document the step answers, such as their offer, opened through this link. --}}
        @if ($document)
            <p class="sx-document">
                <a href="{{ route('step-link.document', $token) }}" target="_blank" rel="noopener">
                    Open your {{ strtolower($document->name()) }} (PDF)
                </a>
            </p>
        @endif

        <div class="sx-questions">
            @foreach ($questions as $field)
                <div wire:key="question-{{ $field->getKey() }}">
                    @include('filament.pages.partials.step-question', [
                        'field' => $field,
                        'under' => 'answers',
                    ])
                </div>
            @endforeach
        </div>

        {{-- A step offering nothing but approval is somebody sending their details, such as
             a candidate's, so its one button says so rather than "Approved". A step
             answering a document accepts or declines it, and a decline says why. --}}
        @php($outcomes = (array) ($step->allowed_outcomes ?? []))
        @php($words = $document ? ['approved' => 'Accept', 'sent_back' => 'Decline'] : [])

        @if ($document && in_array('sent_back', $outcomes, true))
            <div class="sx-questions">
                <x-filament-forms::field-wrapper id="decline-reason" label="If you decline, say why" state-path="reason">
                    <x-filament::input.wrapper :valid="! $errors->has('reason')" class="fi-fo-textarea">
                        <textarea id="decline-reason" rows="3" wire:model="reason"></textarea>
                    </x-filament::input.wrapper>
                </x-filament-forms::field-wrapper>
            </div>
        @endif

        <div class="sx-answers">
            @foreach ($outcomes as $outcome)
                <button
                    type="button"
                    wire:click="answer('{{ $outcome }}')"
                    wire:loading.attr="disabled"
                    @class(['sx-no' => $outcome !== 'approved'])
                >{{ $words[$outcome] ?? ($outcomes === ['approved'] ? 'Send' : ucfirst(str_replace('_', ' ', $outcome))) }}</button>
            @endforeach
        </div>

        {{-- Somebody with no email answers at HR's desk or through a link HR sent on WhatsApp, so a new link is HR's to make (module 10.2, P4, step 4's D4). --}}
        <p class="sx-note">
            @if ($case->whereToReachThem() === null)
                You can answer this once. The link works for {{ \App\Process\StepLink::LastsHours }} hours and can be opened
                {{ \App\Process\StepLink::Opens }} times. If it stops working, ask HR at {{ $case->tenant->name }} for a new one.
            @else
                You can answer this once. The link works for {{ \App\Process\StepLink::LastsHours }} hours from when it was
                sent and can be opened {{ \App\Process\StepLink::Opens }} times; if it stops working it will offer you a new one.
            @endif
        </p>
    @endif
</div>
