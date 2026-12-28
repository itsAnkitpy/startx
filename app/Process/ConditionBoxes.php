<?php

namespace App\Process;

use App\Models\FormField;
use App\Models\ProcessCase;
use App\Settings\SettingDeclaration;
use App\Settings\Settings;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * When a step opens and when a question is asked, as the boxes hold it, and the way back to what is
 * stored (module 12 step 4).
 *
 * Stored, either one is a list of groups. One group is enough, and all of a group has to be true.
 * The boxes cover the two shapes read at a glance: "all of these" is one group, and "any of these"
 * is a group for each line. Anything else, which only an import can write, is said in words and
 * kept as it is.
 *
 * A line looks at `payload.<question>`, `subject.<fact>` or `case.employment_ended_by`, as the
 * server's export writes them. A question's own lines look only at questions.
 */
final class ConditionBoxes
{
    public const Always = 'always';

    public const All = 'all';

    public const Any = 'any';

    public const AsItIs = 'as_it_is';

    /** Not one of the kinds of question: how they are leaving, picked from a list of ours. */
    public const WayOfLeaving = 'way_of_leaving';

    /** An amount typed in the box, and not one of the company's settings. */
    public const Typed = 'typed';

    public const BlankLine = ['about' => null, 'how' => null, 'against' => self::Typed, 'number' => null, 'one' => null, 'several' => []];

    /** What each fact about the person or the exit holds, as the kind of question with the same answers. */
    private const KindsOfFact = [
        'subject.org_unit_id' => FormField::OrgUnitPicker,
        'subject.designation_id' => FormField::DesignationPicker,
        'subject.office_id' => FormField::OfficePicker,
        'subject.manages_anyone' => FormField::Boolean,
        'subject.equipment_issued' => FormField::Boolean,
        'case.employment_ended_by' => self::WayOfLeaving,
    ];

    /** Answered by picking, so compared with one of the picks or several. */
    public const Picked = [
        FormField::Select, FormField::UserPicker, FormField::OrgUnitPicker,
        FormField::DesignationPicker, FormField::OfficePicker, self::WayOfLeaving,
    ];

    /**
     * Everything about the person and the exit that a step may ask, in words.
     *
     * @return array<string, string>
     */
    public static function facts(): array
    {
        return array_map(ucfirst(...), [
            ...Arr::prependKeysWith(ProcessCase::SubjectFacts, 'subject.'),
            ...Arr::prependKeysWith(ProcessCase::ExitFacts, 'case.'),
        ]);
    }

    /**
     * What kind of answer a line looks at, or null for a question not asked here.
     *
     * @param  array<string, string>  $types  the kind of each question asked, by its key
     */
    public static function kindOf(?string $about, array $types): ?string
    {
        return self::KindsOfFact[$about ?? ''] ?? $types[Str::after((string) $about, 'payload.')] ?? null;
    }

    /**
     * The ways one kind of answer can be compared. Written words, a date, a file or several choices
     * can only be answered or not: one letter typed differently would miss, and nobody would know.
     *
     * @return array<string, string>
     */
    public static function ways(?string $about, ?string $kind): array
    {
        $ways = match (true) {
            $kind === null => [],
            in_array($kind, [FormField::Number, FormField::Money], true) => Arr::only(Comparison::Words, ['=', '!=', ...Comparison::Ordering]),
            $kind === FormField::Boolean => ['yes' => 'is yes', 'no' => 'is no'],
            in_array($kind, self::Picked, true) => Arr::only(Comparison::Words, ['=', '!=', ...Comparison::AgainstAList]),
            default => [],
        };

        return $kind === null || isset(self::KindsOfFact[$about ?? '']) ? $ways : [...$ways, 'is_set' => Comparison::Words['is_set']];
    }

    /** Which box takes the other side: `number`, `one` or `several`, or null where there is none. */
    public static function box(?string $kind, ?string $how): ?string
    {
        return match (true) {
            in_array($how, [null, 'is_set', 'yes', 'no'], true) => null,
            in_array($how, Comparison::AgainstAList, true) => 'several',
            in_array($kind, self::Picked, true) => 'one',
            default => 'number',
        };
    }

    /**
     * The settings an answer of this kind can be compared with, in words. Only an amount has any.
     *
     * @return array<string, string>
     */
    public static function settings(?string $kind): array
    {
        return $kind !== FormField::Money ? [] : array_map(
            fn (SettingDeclaration $setting): string => "\"{$setting->label}\" in Settings",
            array_filter(Settings::declared(), fn (SettingDeclaration $setting): bool => $setting->type === 'money'),
        );
    }

    /**
     * What the boxes open with: which of the choices, and its lines. One blank line where there
     * are none, so that choosing "only if" shows the first at once.
     *
     * @param  array<mixed>|null  $stored
     * @param  array<string, string>  $types
     * @return array{string, list<array<string, mixed>>}
     */
    public static function open(?array $stored, array $types, bool $ofAStep): array
    {
        $groups = array_filter((array) $stored);

        if ($groups === []) {
            return [self::Always, [self::BlankLine]];
        }

        $isAny = count($groups) > 1;
        $lines = [];

        foreach ($groups as $group) {
            foreach ((array) $group as $condition) {
                $lines[] = is_array($condition) ? self::line($condition, $types, $ofAStep) : null;
            }
        }

        return in_array(null, $lines, true) || ($isAny && count($lines) !== count($groups))
            ? [self::AsItIs, [self::BlankLine]]
            : [$isAny ? self::Any : self::All, $lines];
    }

    /**
     * What to store for what is in the boxes. Boxes nobody changed give back what was stored,
     * exactly, and so do boxes the screen did not offer.
     *
     * @param  array<array<string, mixed>>  $lines
     * @param  array<mixed>|null  $stored
     * @param  array<string, string>  $types
     * @return array<mixed>|null
     */
    public static function close(?string $choice, array $lines, ?array $stored, array $types, bool $ofAStep): ?array
    {
        [$was, $wereLines] = self::open($stored, $types, $ofAStep);

        if ($choice === null || $choice === self::AsItIs) {
            return $stored;
        }

        $groups = self::groups($choice, $lines, $types, $ofAStep);

        // Exactly the same, because "1.1" and "1.10" are equal to PHP and two different choices.
        return $was !== self::AsItIs && $groups === self::groups($was, $wereLines, $types, $ofAStep) ? $stored : $groups;
    }

    /**
     * @param  array<array<string, mixed>>  $lines
     * @param  array<string, string>  $types
     * @return list<list<array<string, mixed>>>
     */
    private static function groups(string $choice, array $lines, array $types, bool $ofAStep): array
    {
        // A line half filled in says nothing yet. The boxes are required, so none is ever saved.
        $conditions = array_values(array_filter(array_map(
            fn (array $line): ?array => self::condition($line, $types, $ofAStep),
            $lines,
        )));

        return match (true) {
            $choice === self::Always, $conditions === [] => [],
            $choice === self::Any => array_map(fn (array $condition): array => [$condition], $conditions),
            default => [$conditions],
        };
    }

    /**
     * One stored comparison in the boxes, or null where they could not write it back.
     *
     * @param  array<string, mixed>  $condition
     * @param  array<string, string>  $types
     * @return array<string, mixed>|null
     */
    private static function line(array $condition, array $types, bool $ofAStep): ?array
    {
        $about = ($ofAStep ? $condition['source'] ?? '' : 'payload').'.'.(is_string($condition['field'] ?? null) ? $condition['field'] : '');
        $kind = self::kindOf($about, $types);
        $value = $condition['value'] ?? null;
        $how = $kind === FormField::Boolean && ($condition['operator'] ?? null) === '=' && is_bool($value)
            ? ($value ? 'yes' : 'no')
            : $condition['operator'] ?? null;

        // True and false read as any text at all when compared, and only a yes or no holds one.
        if (! is_string($how) || ($kind !== FormField::Boolean && in_array(true, array_map(is_bool(...), Arr::wrap($value)), true))) {
            return null;
        }

        $box = self::box($kind, $how);
        $line = [...self::BlankLine, 'about' => $about, 'how' => $how];

        if (isset($condition['setting'])) {
            $line['against'] = $condition['setting'];
        } elseif ($box !== null) {
            $line[$box] = $value;
        }

        return self::condition($line, $types, $ofAStep) == $condition ? $line : null;
    }

    /**
     * One line of the boxes as it is stored, or null for one not filled in.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, string>  $types
     * @return array<string, mixed>|null
     */
    private static function condition(array $line, array $types, bool $ofAStep): ?array
    {
        $about = $line['about'] ?? null;
        $how = $line['how'] ?? null;
        $kind = self::kindOf($about, $types);

        if (! is_string($how) || ! isset(self::ways($about, $kind)[$how])) {
            return null;
        }

        [$source, $field] = explode('.', $about, 2);
        $isYesOrNo = in_array($how, ['yes', 'no'], true);
        $condition = [...($ofAStep ? ['source' => $source] : []), 'field' => $field, 'operator' => $isYesOrNo ? '=' : $how];

        // Kept as what it is: a department by its number, a choice by its own name, whatever it looks like.
        $picked = fn (mixed $pick): int|string => in_array($kind, [FormField::Select, self::WayOfLeaving], true) ? (string) $pick : (int) $pick;
        $box = self::box($kind, $how);
        $given = $box === null ? null : $line[$box] ?? null;

        if ($ofAStep && $box === 'number' && isset(self::settings($kind)[$line['against'] ?? ''])) {
            return [...$condition, 'setting' => $line['against']];
        }

        return match (true) {
            $isYesOrNo => [...$condition, 'value' => $how === 'yes'],
            $box === null => $condition,
            $box === 'number' => is_numeric($given) ? [...$condition, 'value' => $given + 0] : null,
            $box === 'several' => is_array($given) && $given !== [] ? [...$condition, 'value' => array_values(array_map($picked, $given))] : null,
            default => is_scalar($given) && $given !== '' ? [...$condition, 'value' => $picked($given)] : null,
        };
    }
}
