{{--
    Starting an onboarding for one candidate from an approved hiring request.

    What the request asked for and how many of its positions have been started sit above
    the onboarding's own first step, drawn by the partial the raise screen draws with. The
    press is checked again on the server, the count included, under the request's lock.

    Spacing is written as a plain style, as on the raise screen.
--}}
<x-filament-panels::page>
    <x-filament::section>
        <div style="display: grid; row-gap: 1.25rem;">
            @include('filament.pages.partials.subject-panel', ['case' => $request])

            <p style="font-size: 0.875rem;">
                Hiring request #{{ $request->number }} is for {{ $positions }} {{ $positions === 1 ? 'position' : 'positions' }}.
                {{ $started === 0 ? 'No onboarding has been started from it yet.' : $started.' '.($started === 1 ? 'onboarding has' : 'onboardings have').' been started from it.' }}
            </p>

            @if ($questions->isNotEmpty())
                <x-filament::fieldset label="The candidate">
                    <div style="display: grid; row-gap: 1rem;">
                        @foreach ($questions as $field)
                            @include('filament.pages.partials.step-question', [
                                'field' => $field,
                                'under' => 'answers',
                            ])
                        @endforeach
                    </div>
                </x-filament::fieldset>
            @endif

            <p style="font-size: 0.875rem;">The candidate is emailed a link at once, to check their email and phone. With no email, you go through it with them from the case.</p>

            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem;">
                <x-filament::button color="success" wire:click="start" wire:loading.attr="disabled">
                    Start onboarding
                </x-filament::button>

                <span wire:loading wire:target="start" style="font-size: 0.875rem;">
                    Starting…
                </span>
            </div>
        </div>
    </x-filament::section>

    {{--
        Several candidates at once, from a CSV saved out of Excel (step 7). The pickers are
        chosen here once for every line (P26); the file holds the rest. A line that is wrong
        is listed below by the row Excel shows it on, and the rest are started.
    --}}
    <x-filament::section heading="Or start several from a file">
        <div style="display: grid; row-gap: 1.25rem;">
            <p style="font-size: 0.875rem;">
                One candidate a row, with the columns of the example file: {{ implode(', ', $columns) }}.
                Dates are read day first, like 15-01-2027. In Excel, save it as "CSV UTF-8", with up to 100 candidates and 1 MB.
                Every candidate in the file gets what is chosen below.
            </p>

            @foreach ($chosenForTheFile as $field)
                @include('filament.pages.partials.step-question', [
                    'field' => $field,
                    'under' => 'forTheFile',
                ])
            @endforeach

            @php($attached = $this->attachedTo('candidates'))

            <x-filament-forms::field-wrapper id="candidates-file" label="The file" required state-path="candidates">
                <input
                    type="file"
                    id="candidates-file"
                    accept=".csv,text/csv"
                    wire:model="candidates"
                    style="position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border-width: 0;"
                />

                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem;">
                    <x-filament::button tag="label" for="candidates-file" color="gray" size="sm" icon="heroicon-m-paper-clip">
                        {{ $attached ? 'Choose a different file' : 'Choose a file' }}
                    </x-filament::button>

                    <span wire:loading wire:target="candidates" style="font-size: 0.875rem;">Attaching…</span>

                    @if ($attached)
                        <x-filament::badge color="success" icon="heroicon-m-paper-clip" style="max-width: 100%; overflow-wrap: anywhere;">
                            {{ $attached }}
                        </x-filament::badge>
                    @endif

                    <x-filament::link tag="button" wire:click="exampleFile" size="sm" icon="heroicon-m-arrow-down-tray">
                        Download the example file
                    </x-filament::link>
                </div>
            </x-filament-forms::field-wrapper>

            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem;">
                <x-filament::button color="success" wire:click="startFromTheFile" wire:loading.attr="disabled">
                    Start from the file
                </x-filament::button>

                <span wire:loading wire:target="startFromTheFile" style="font-size: 0.875rem;">Starting…</span>
            </div>

            @if ($problems !== [])
                <x-filament::fieldset label="Not started">
                    <ul style="display: grid; row-gap: 0.5rem; font-size: 0.875rem;">
                        @foreach ($problems as $row => $wrong)
                            <li><strong>Row {{ $row }}:</strong> {{ implode(' ', $wrong) }}</li>
                        @endforeach
                    </ul>
                </x-filament::fieldset>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
