<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\FormField;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Starting an onboarding for every candidate in a file, from one approved hiring request
 * (module 10 step 7: P3, P26, P27, P28).
 *
 * A CSV saved from Excel, one candidate a line, with a column for each of the onboarding's
 * first questions except the pickers, which are chosen once on the page for every line. Each
 * line is checked by the first step's own rules and started through
 * {@see Onboarding::start()}, the same door as one typed by hand. A bad line is reported by
 * the row Excel shows it on, and the rest go ahead; good lines past the request's positions
 * start nothing at all.
 */
final class CandidateSheet
{
    /** Chosen once on the page, because a file cannot name a record HR never sees (P26). */
    public const ChosenOnThePage = [FormField::UserPicker, FormField::OrgUnitPicker, FormField::DesignationPicker, FormField::OfficePicker];

    /** What a cell of text cannot answer: a document, several choices, items set aside. */
    private const NotInAFile = [FormField::File, FormField::Multiselect, FormField::Equipment];

    /** The most candidates one file starts, each started and emailed inside the press. */
    private const MostCandidates = 100;

    /** Day first, as India writes a date and as Excel saves one there (finding 31). */
    private const DateForms = ['Y-m-d', 'd-m-Y', 'd/m/Y', 'd.m.Y', 'd-M-Y'];

    /**
     * The first step's questions a file has a column for.
     *
     * @return Collection<int, FormField>
     */
    public function columns(ProcessStep $first): Collection
    {
        return (new StepForm)->fields($first)
            ->reject(fn (FormField $field): bool => in_array($field->type, [...self::ChosenOnThePage, ...self::NotInAFile], true))
            ->values();
    }

    /** The example file: the headings alone, behind the three bytes that make Excel read it as UTF-8. */
    public function example(ProcessStep $first): string
    {
        $handle = fopen('php://memory', 'r+');
        fputcsv($handle, $this->columns($first)->pluck('label')->all(), escape: '');
        rewind($handle);

        return "\xEF\xBB\xBF".stream_get_contents($handle);
    }

    /**
     * Start an onboarding for every good line, or for none if they would pass the positions.
     *
     * **Under the request's lock to the last line**, so nobody's start lands between the count
     * and the writes. Each line is its own savepoint inside it, through the start's own
     * transaction, and nothing is emailed until all of it is written.
     *
     * ponytail: every line starts and is emailed inside this one request, so a file holds at
     * most 100 candidates, which suits the tens a request is raised for; a queue when a client
     * uploads hundreds.
     *
     * @param  string  $text  the file as uploaded
     * @param  array<string, mixed>  $picks  the answers chosen once on the page
     * @return array{started: int, refused: ?string, problems: array<int, list<string>>}
     */
    public function start(ProcessCase $request, User $by, string $text, array $picks): array
    {
        $onboarding = new Onboarding;
        $first = $onboarding->process()?->steps->first() ?? throw ProcessRefused::noOnboardingIsLive();

        if (! $onboarding->mayStart($by, $request)) {
            throw ProcessRefused::notAnOnboardingYouMayStart();
        }

        [$ready, $problems] = $this->checked($first, $this->lines($first, $text), $picks);

        return DB::transaction(function () use ($onboarding, $request, $by, $ready, $problems): array {
            $request = ProcessCase::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            // Asked before the count, so a candidate already here does not take a position.
            foreach ($ready as $row => $answers) {
                try {
                    $onboarding->refuseIfAlreadyBeingOnboarded($answers);
                    (new NewEmployee)->refuseIfTheyAreKnown($answers);
                } catch (ProcessRefused $refused) {
                    $problems[$row] = [$refused->getMessage()];
                    unset($ready[$row]);
                }
            }

            ksort($problems);
            $room = max(0, $onboarding->positions($request) - $onboarding->startedFrom($request));

            if (count($ready) > $room) {
                $refused = ProcessRefused::moreInTheFileThanPositions(count($ready), $room)->getMessage();

                return ['started' => 0, 'refused' => $refused, 'problems' => $problems];
            }

            $started = 0;

            foreach ($ready as $row => $answers) {
                try {
                    $onboarding->start($request, $by, $answers);
                    $started++;
                } catch (ProcessRefused $refused) {
                    $problems[$row] = [$refused->getMessage()];
                }
            }

            ksort($problems);

            return ['started' => $started, 'refused' => null, 'problems' => $problems];
        });
    }

    /**
     * The file's lines by the row Excel shows each on, the heading being row 1, as
     * `question => what the cell says`. A line with nothing in it is skipped but counted.
     *
     * Refused whole when the first step always asks what no cell can answer, when a heading
     * is not a column of the file, so a "Surname" is not dropped without a word, or when a
     * question always asked has no column.
     *
     * @return array<int, array<string, string>>
     */
    private function lines(ProcessStep $first, string $text): array
    {
        $alwaysAsked = fn (FormField $field): bool => $field->required && empty($field->visible_if);
        $cannot = (new StepForm)->fields($first)
            ->filter(fn (FormField $field): bool => $alwaysAsked($field) && in_array($field->type, self::NotInAFile, true));

        if ($cannot->isNotEmpty()) {
            throw ProcessRefused::askedWhatAFileCannotAnswer($cannot->pluck('label')->join(', ', ' and '));
        }

        // Excel's plain "CSV" is Windows-1252, which Postgres refuses as it stands, and "CSV
        // UTF-8" starts with three bytes that would stick to the first heading (finding 31).
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        $handle = fopen('php://memory', 'r+');
        fwrite($handle, (string) preg_replace('/^\xEF\xBB\xBF/', '', $text));
        rewind($handle);

        $columns = $this->columns($first);
        $byLabel = $columns->mapWithKeys(fn (FormField $field): array => [mb_strtolower(trim($field->label)) => $field->key]);
        $names = array_map(fn (?string $name): string => trim((string) $name), fgetcsv($handle, escape: '') ?: []);
        $heading = array_map(fn (string $name): ?string => $byLabel[mb_strtolower($name)] ?? null, $names);
        $unread = array_filter($names, fn (string $name, int $at): bool => $name !== '' && $heading[$at] === null, ARRAY_FILTER_USE_BOTH);

        if ($unread !== []) {
            fclose($handle);
            $quoted = collect($unread)->map(fn (string $name): string => "\"{$name}\"")->join(', ');

            throw ProcessRefused::notASheetOfCandidates(count($unread) === 1
                ? "The file has a column this page does not read: {$quoted}. Rename or remove it."
                : "The file has columns this page does not read: {$quoted}. Rename or remove them.");
        }

        $missing = $columns->filter($alwaysAsked)->reject(fn (FormField $field): bool => in_array($field->key, $heading, true));

        if ($missing->isNotEmpty()) {
            fclose($handle);

            throw ProcessRefused::notASheetOfCandidates('The file has no column for '.$missing->pluck('label')->join(', ', ' or ').'.');
        }

        $lines = [];

        for ($row = 2; ($cells = fgetcsv($handle, escape: '')) !== false; $row++) {
            $line = [];

            foreach ($heading as $at => $key) {
                $cell = trim((string) ($cells[$at] ?? ''));

                if ($key !== null && $cell !== '') {
                    $line[$key] = $cell;
                }
            }

            if ($line !== []) {
                $lines[$row] = $line;
            }
        }

        fclose($handle);

        if ($lines === []) {
            throw ProcessRefused::notASheetOfCandidates('The file has no candidates in it.');
        }

        if (count($lines) > self::MostCandidates) {
            throw ProcessRefused::moreInTheFileThanOnePressStarts(count($lines), self::MostCandidates);
        }

        return $lines;
    }

    /**
     * Each line read against the first step's own rules, with the page's choices added. A
     * line the start would refuse for want of a phone is refused here, so it is not counted
     * against the positions, and a personal email already on a line going ahead is refused the
     * second time, as is the same phone and first name, with an email or without (P7).
     *
     * @param  array<int, array<string, string>>  $lines
     * @param  array<string, mixed>  $picks
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, list<string>>}
     */
    private function checked(ProcessStep $first, array $lines, array $picks): array
    {
        $forms = new StepForm;
        $labels = $forms->labels($first);
        $columns = $this->columns($first);
        $dates = $columns->where('type', FormField::Date)->pluck('key');
        $yesOrNo = $columns->where('type', FormField::Boolean)->pluck('key');
        $choices = $columns->where('type', FormField::Select);
        $ready = $problems = $seen = $seenPhones = [];

        foreach ($lines as $row => $line) {
            $wrong = $unreadable = [];

            foreach ($dates as $key) {
                if (! isset($line[$key])) {
                    continue;
                }

                $read = $this->dayFirst($line[$key]);

                if ($read === null) {
                    $wrong[] = "{$labels[$key]} \"{$line[$key]}\" is not a date written like 15-01-2027.";
                    $unreadable[] = $key;
                }

                $line[$key] = $read ?? $line[$key];
            }

            // Yes or No as HR types it: the yes/no rule takes only 1 or 0, and a condition would read "No" as a yes.
            foreach ($yesOrNo as $key) {
                if (isset($line[$key])) {
                    $line[$key] = match (mb_strtolower($line[$key])) {
                        'yes', 'true', '1' => true,
                        'no', 'false', '0' => false,
                        default => $line[$key],
                    };
                }
            }

            // A choice by its words, because what it is stored as is shown to nobody.
            foreach ($choices as $question) {
                if (isset($line[$question->key])) {
                    $said = mb_strtolower($line[$question->key]);
                    $chosen = collect((array) $question->options)->first(fn (array $option): bool => mb_strtolower(trim((string) ($option['label'] ?? ''))) === $said);
                    $line[$question->key] = $chosen['value'] ?? $line[$question->key];
                }
            }

            $answers = $forms->answered([...$line, ...$picks]);
            $rules = Arr::except($forms->rules($first, $answers), $unreadable);
            $wrong = [...$wrong, ...Validator::make($answers, $rules, ['boolean' => 'The :attribute field must be Yes or No.'], $labels)->errors()->all()];

            $email = mb_strtolower((string) ($answers[ProcessCase::PersonalEmail] ?? ''));
            $phoneAndName = Onboarding::squashed($answers[ProcessCase::PersonalPhone] ?? null).'|'.Onboarding::squashed($answers['first_name'] ?? null);

            if ($wrong === [] && trim((string) ($answers[ProcessCase::PersonalPhone] ?? '')) === '') {
                $wrong[] = ProcessRefused::aCandidateNeedsAPhone()->getMessage();
            }

            // The same email as a line going ahead, or else the same phone and first name,
            // whichever of the two lines has an email (P7).
            if ($email !== '' && isset($seen[$email])) {
                $wrong[] = 'The same personal email as row '.$seen[$email].'.';
            } elseif (isset($seenPhones[$phoneAndName])) {
                $wrong[] = 'The same phone and first name as row '.$seenPhones[$phoneAndName].'.';
            }

            if ($wrong === []) {
                $ready[$row] = $answers;
                $seen[$email] = $row;
                $seenPhones[$phoneAndName] ??= $row;
            } else {
                $problems[$row] = $wrong;
            }
        }

        return [$ready, $problems];
    }

    /** A date as the file writes it, read day first and given back as 2027-01-15, or null. */
    private function dayFirst(string $written): ?string
    {
        foreach (self::DateForms as $form) {
            $date = DateTimeImmutable::createFromFormat('!'.$form, $written);

            // Not 31-02 rolled over into March, and not a two-digit year read as the year 27.
            if ($date !== false && DateTimeImmutable::getLastErrors() === false && $date->format('Y') >= 1900) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }
}
