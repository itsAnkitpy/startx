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
        <h1>{{ $step->name }}</h1>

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
             a candidate's, so its one button says so rather than "Approved". --}}
        @php($outcomes = (array) ($step->allowed_outcomes ?? []))

        <div class="sx-answers">
            @foreach ($outcomes as $outcome)
                <button
                    type="button"
                    wire:click="answer('{{ $outcome }}')"
                    wire:loading.attr="disabled"
                    @class(['sx-no' => $outcome !== 'approved'])
                >{{ $outcomes === ['approved'] ? 'Send' : ucfirst(str_replace('_', ' ', $outcome)) }}</button>
            @endforeach
        </div>

        <p class="sx-note">
            You can answer this once. The link works for {{ \App\Process\StepLink::LastsHours }} hours from when it was
            sent and can be opened {{ \App\Process\StepLink::Opens }} times; if it stops working it will offer you a new one.
        </p>
    @endif
</div>
