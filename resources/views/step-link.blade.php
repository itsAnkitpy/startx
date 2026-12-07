{{--
    The one page somebody with no account ever sees.

    They have no login, no queue and no other screen in this product, so everything they
    need to answer the question is on this page and nothing else is: which company is
    asking, what the step is, and the questions the step asks. Like the wrong-address page
    it needs no front-end build — somebody outside the company must never meet a blank
    page because assets were not compiled. The question boxes are Filament's, so the page
    links the stylesheet Filament ships ready-made rather than the one the panel compiles.
--}}
<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $step->nameForTheirLink() }} — {{ $case->tenant->name }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <meta name="theme-color" content="#0a0e14">

    {{-- Nothing here should be indexed or carried to another site: the address itself is
         the permission, and a referrer header hands it to whatever is linked next. --}}
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">

    @filamentStyles
    {{ \Filament\Support\Facades\FilamentAsset::getTheme('app')->getHtml() }}

    <x-brand-backdrop />

    <style>
        /* The panel sets its own blue; a page outside it would get Filament's amber. */
        :root { --primary-500: var(--sx-primary); --primary-600: var(--sx-primary); }

        body {
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 2rem;
            font-family: var(--sx-body);
            color: var(--sx-text);
            background: var(--sx-ground);
            background-image:
                radial-gradient(680px 460px at 14% 18%, rgba(110, 136, 255, 0.18), transparent 60%),
                radial-gradient(560px 520px at 88% 82%, rgba(143, 163, 255, 0.12), transparent 62%);
            color-scheme: dark;
            -webkit-font-smoothing: antialiased;
        }

        main {
            position: relative;
            z-index: 2;
            width: min(34rem, 100%);
            padding: 38px 34px;
            border: 1px solid var(--sx-hair);
            border-radius: 22px;
            background: var(--sx-panel);
            backdrop-filter: blur(24px) saturate(140%);
            box-shadow: 0 40px 90px -30px rgba(0, 0, 0, 0.85);
        }

        .sx-wordmark {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 22px;
            font-family: var(--sx-display);
            font-size: 1.1rem;
            font-weight: 600;
        }

        .sx-wordmark svg { height: 24px; width: auto; fill: var(--sx-text); }

        .sx-wordmark b { font-weight: inherit; color: var(--sx-primary-bright); }

        h1 { margin: 0 0 0.4rem; font-family: var(--sx-display); font-size: 1.35rem; font-weight: 600; }

        /* In the layer Filament's own styles come after, so a refusal under a box stays red. */
        @layer base {
            p { margin: 0 0 0.5rem; color: var(--sx-muted); font-size: 0.92rem; line-height: 1.65; }
        }

        .sx-questions { display: grid; row-gap: 1.25rem; margin-top: 22px; }

        .sx-answers { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 22px; }

        .sx-answers button {
            flex: 1 1 10rem;
            padding: 12px 18px;
            border: 1px solid var(--sx-hair);
            border-radius: 12px;
            background: var(--sx-primary-bright);
            color: var(--sx-ground);
            font: inherit;
            font-weight: 600;
            cursor: pointer;
        }

        .sx-answers button.sx-no { background: transparent; color: var(--sx-text); }

        .sx-answers button:hover { filter: brightness(1.08); }

        .sx-answers button:disabled { opacity: 0.6; cursor: default; }

        .sx-note { margin-top: 22px; font-size: 0.82rem; }

        .sx-document { margin-top: 18px; }

        .sx-document a { color: var(--sx-primary-bright); font-weight: 600; }

        .sx-refused {
            margin-top: 22px;
            padding: 12px 14px;
            border: 1px solid rgba(255, 138, 138, 0.45);
            border-radius: 12px;
            background: rgba(255, 96, 96, 0.12);
            color: #ffc9c9;
            white-space: pre-line;
        }
    </style>
</head>
<body>
    <main>
        <span class="sx-wordmark">
            <x-brand-mark />
            Start<b>X</b>
        </span>

        @livewire(\App\Filament\Pages\AnswerThroughALink::class, ['token' => $token])
    </main>

    {{-- A link that stops working while its page is open sends the browser back to its own
         address, which refuses. Livewire would draw that refusal in a box over the form,
         where it can be closed; the page itself has to go there. --}}
    <script>
        document.addEventListener('livewire:init', () => {
            Livewire.interceptRequest(({ onError }) => {
                onError(({ response, preventDefault }) => {
                    if (response.redirected) {
                        preventDefault();
                        window.location.href = response.url;
                    }
                });
            });
        });
    </script>
</body>
</html>
