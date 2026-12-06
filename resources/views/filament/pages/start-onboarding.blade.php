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

            <p style="font-size: 0.875rem;">The candidate is emailed a link at once, to check their email and phone.</p>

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
</x-filament-panels::page>
