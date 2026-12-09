<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\Designation;
use App\Models\EmployeeAsset;
use App\Models\IssuedDocument;
use App\Models\Office;
use App\Models\ProcessCase;
use App\Models\SettlementLine;
use App\Models\Tenant;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use finfo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Tiptap\Editor;

/**
 * A letter, a leaver's relieving or experience letter or a candidate's offer or appointment: the client's
 * wording with the person's details in it, drawn as a PDF and kept exactly as it was drawn. The settlement statement is drawn
 * and kept the same way, from our own page rather than a client's wording.
 *
 * **Everything between the client's editor and the PDF engine is a security boundary.** The
 * engine reads any file or image the HTML names, and the wording is HTML a client
 * administrator wrote. So the HTML that reaches it is only ever: our own page; the leaver's
 * details and the signer's name and designation, as plain text; the letterhead, footer and
 * signature, each a PNG or JPEG's own bytes inside the page; and the client's wording after
 * a cleaner far narrower than Filament's own, which keeps inline styles and images for the
 * screens.
 *
 * Tokens are Filament's, filled by Filament's renderer. A token is only something inserted
 * from the editor's list, never text that looks like one, so `{{ 1 + 1 }}` typed in a letter
 * prints as typed. A token the list does not have gets no value and prints as nothing.
 * `App\Notifications\Wording` is not used: it escapes nothing, which is right for a
 * plain-text email and wrong for HTML.
 */
final class Letter
{
    /** In bytes, the filled wording's limit, past which the cleaner would cut it. */
    private const LongestWording = 500000;

    /** The letters a client writes, as the letters screen names them. */
    public const Kinds = [
        IssuedDocument::RelievingLetter => 'Relieving letter',
        IssuedDocument::ExperienceLetter => 'Experience letter',
        IssuedDocument::OfferLetter => 'Offer letter',
        IssuedDocument::AppointmentLetter => 'Appointment letter',
    ];

    /** Every token a leaver's letter may name, as the editor's side panel lists it. */
    public const Tokens = [
        'person.name' => 'Name',
        'person.employee_code' => 'Employee code',
        'person.designation' => 'Designation',
        'person.joining_date' => 'Joining date',
        'case.last_working_day' => 'Last working day',
        'company.name' => 'Company name',
        'letter.issued_on' => 'Date of issue',
    ];

    /**
     * Every token an offer or an appointment letter may name (P7): the candidate has no
     * employee code and no last day, and both letters name what was agreed for them.
     */
    public const OfferTokens = [
        'person.name' => 'Name',
        'person.designation' => 'Designation',
        'offer.annual_pay' => 'Annual pay',
        'person.joining_date' => 'Joining date',
        'person.office' => 'Office',
        'person.reports_to' => 'Reporting manager',
        'company.name' => 'Company name',
        'letter.issued_on' => 'Date of issue',
    ];

    /**
     * The tokens a kind of letter may name.
     *
     * @return array<string, string>
     */
    public static function tokensOf(string $kind): array
    {
        return in_array($kind, [IssuedDocument::OfferLetter, IssuedDocument::AppointmentLetter], true) ? self::OfferTokens : self::Tokens;
    }

    /**
     * The details a letter on this case may name, keyed by token: a leaver's, or a candidate's.
     *
     * @return array<string, string>
     */
    public function tokensFor(ProcessCase $case): array
    {
        return $case->subject === null ? $this->candidateTokens($case) : $this->leaverTokens($case);
    }

    /**
     * A candidate's details, from the onboarding's own answers and the hiring request's beneath
     * them, each at its latest answer: the pay and joining date HR typed on the offer, the
     * designation the request asked for, and the office and manager picked at the start.
     *
     * @return array<string, string>
     */
    private function candidateTokens(ProcessCase $case): array
    {
        $answers = $case->answersSoFar();
        $id = fn (string $question): ?int => is_numeric($answers[$question] ?? null) ? (int) $answers[$question] : null;
        $pay = $answers['annual_ctc'] ?? null;
        $joining = $answers['joining_date'] ?? null;

        return [
            'person.name' => (string) $case->candidateName(),
            'person.designation' => (string) Designation::query()->find($id('designation'))?->name,
            'offer.annual_pay' => is_numeric($pay) ? self::inRupees((float) $pay) : '',
            'person.joining_date' => is_string($joining) && $joining !== '' ? CarbonImmutable::parse($joining)->format('j F Y') : '',
            'person.office' => (string) Office::query()->find($id(ProcessCase::CandidateOffice))?->name,
            'person.reports_to' => (string) User::query()->find($id('reports_to'))?->name,
            ...$this->companyTokens($case->tenant),
        ];
    }

    /** A yearly figure in rupees as Indian letters print it: "₹7,00,000", with paise only when it has some. */
    private static function inRupees(float $rupees): string
    {
        return Number::currency($rupees, 'INR', 'en_IN', floor($rupees) === $rupees ? 0 : 2);
    }

    /**
     * The leaver's details a relieving letter may name, keyed by token.
     *
     * Read from the job row the exit pinned when it opened, as the exit's page reads them, and
     * the last working day from the exit itself, which HR can correct. A fact never recorded
     * prints as nothing rather than as a placeholder, because the page is a letter.
     *
     * @return array<string, string>
     */
    private function leaverTokens(ProcessCase $case): array
    {
        $record = $case->subjectEmploymentRecord;

        return [
            'person.name' => $case->subject->name,
            'person.employee_code' => $record?->employee_code ?? '',
            'person.designation' => $record?->recorded_designation_name ?? '',
            'person.joining_date' => $record?->joining_date?->format('j F Y') ?? '',
            'case.last_working_day' => ($case->statutory_from ?? $record?->last_working_day)?->format('j F Y') ?? '',
            ...$this->companyTokens($case->tenant),
        ];
    }

    /**
     * Made-up details for the preview, so Meera reads her page as a letter before anybody has
     * one. The company and the date are her company's own.
     *
     * @return array<string, string>
     */
    public function sampleTokens(Tenant $company, string $kind): array
    {
        $today = now($company->timezone);

        if (self::tokensOf($kind) === self::OfferTokens) {
            return [
                'person.name' => 'Arjun Mehta',
                'person.designation' => 'Senior Executive',
                'offer.annual_pay' => self::inRupees(650000),
                'person.joining_date' => $today->addMonth()->startOfMonth()->format('j F Y'),
                'person.office' => 'Head office',
                'person.reports_to' => 'Kavita Rao',
                ...$this->companyTokens($company),
            ];
        }

        return [
            'person.name' => 'Arjun Mehta',
            'person.employee_code' => 'EMP-0417',
            'person.designation' => 'Senior Executive',
            'person.joining_date' => $today->subYears(3)->startOfMonth()->format('j F Y'),
            'case.last_working_day' => $today->format('j F Y'),
            ...$this->companyTokens($company),
        ];
    }

    /**
     * The wording a letter prints until the company writes its own: plain and generic, and
     * nobody's policy (P1).
     */
    public static function starterWording(string $kind): string
    {
        $token = static fn (string $name): string => '<span data-type="mergeTag" data-id="'.$name.'"></span>';

        return match ($kind) {
            IssuedDocument::RelievingLetter => '<p>'.$token('letter.issued_on').'</p>'
                .'<p>'.$token('person.name').'<br>Employee code: '.$token('person.employee_code').'</p>'
                .'<h3>Relieving letter</h3>'
                .'<p>Dear '.$token('person.name').',</p>'
                .'<p>This is to confirm that you have been relieved of your duties as '.$token('person.designation')
                .' at '.$token('company.name').' with effect from the close of business on '
                .$token('case.last_working_day').'. You were with us from '.$token('person.joining_date').'.</p>'
                .'<p>We thank you for your work with us and wish you well in the future.</p>'
                .'<p>Yours sincerely,<br>For '.$token('company.name').'</p>',
            IssuedDocument::ExperienceLetter => '<p>'.$token('letter.issued_on').'</p>'
                .'<h3>Experience letter</h3>'
                .'<p><strong>To whom it may concern</strong></p>'
                .'<p>This is to certify that '.$token('person.name').', employee code '.$token('person.employee_code')
                .', worked with '.$token('company.name').' from '.$token('person.joining_date').' to '
                .$token('case.last_working_day').'. At the time of leaving, '.$token('person.name')
                .' held the designation of '.$token('person.designation').'.</p>'
                .'<p>We wish '.$token('person.name').' every success in the future.</p>'
                .'<p>For '.$token('company.name').'</p>',
            IssuedDocument::OfferLetter => '<p>'.$token('letter.issued_on').'</p>'
                .'<p>'.$token('person.name').'</p>'
                .'<h3>Offer of employment</h3>'
                .'<p>Dear '.$token('person.name').',</p>'
                .'<p>We are pleased to offer you the position of '.$token('person.designation').' at '
                .$token('company.name').'. You will be based at our '.$token('person.office').' and will report to '
                .$token('person.reports_to').'.</p>'
                .'<p>Your annual pay will be '.$token('offer.annual_pay').'. We would like you to join us on '
                .$token('person.joining_date').'.</p>'
                .'<p>Please accept or decline this offer through the link we have sent you.</p>'
                .'<p>Yours sincerely,<br>For '.$token('company.name').'</p>',
            // The four items the labour code's Central Rules list: wages, designation, social
            // security and the nature of the duties. No Aadhaar token (P7).
            IssuedDocument::AppointmentLetter => '<p>'.$token('letter.issued_on').'</p>'
                .'<p>'.$token('person.name').'</p>'
                .'<h3>Letter of appointment</h3>'
                .'<p>Dear '.$token('person.name').',</p>'
                .'<p>Further to your acceptance of our offer, we are pleased to appoint you as '
                .$token('person.designation').' at '.$token('company.name').' from '.$token('person.joining_date')
                .'. You will be based at our '.$token('person.office').' and will report to '
                .$token('person.reports_to').'.</p>'
                .'<p><strong>Wages.</strong> Your annual pay will be '.$token('offer.annual_pay').', paid monthly.</p>'
                .'<p><strong>Nature of duties.</strong> The duties of your role as '.$token('person.designation')
                .', as your reporting manager explains them to you, and other work reasonably given to you.</p>'
                .'<p><strong>Social security.</strong> You will be covered by the provident fund, employees\' state '
                .'insurance and gratuity, as the law applies to you.</p>'
                .'<p>Please confirm that you have received this letter through the link we have sent you.</p>'
                .'<p>Yours sincerely,<br>For '.$token('company.name').'</p>',
        };
    }

    /**
     * @return array{'company.name': string, 'letter.issued_on': string}
     */
    private function companyTokens(Tenant $company): array
    {
        return [
            // The registered name when the company has one: the setup screen promises it
            // is the one on letters.
            'company.name' => $company->legal_name ?: $company->name,

            // The company's own calendar: the letter is the company's, dated where it is.
            'letter.issued_on' => now($company->timezone)->format('j F Y'),
        ];
    }

    /**
     * The whole HTML page handed to the PDF engine.
     *
     * @param  array<string, string>  $tokens  each token's value, printed as plain text
     * @param  string|array<string, mixed>  $wording  as Filament's editor stores it, or holds it before a save
     * @param  array{letterhead?: string|null, footer?: string|null, signature?: string|null, signed_by?: string, signed_as?: string}  $around  what the page puts around the wording; each picture is its bytes, a PNG or a JPEG and nothing else
     */
    public function page(array $tokens, string|array $wording, array $around = []): string
    {
        // Filament's renderer looks every image in the wording up on a disk, by a path the
        // wording itself carries, and writes a signed address to the file into the page. A
        // letter has no images, so it looks nothing up.
        $renderer = new class($wording) extends RichContentRenderer
        {
            protected function processFileAttachments(Editor $editor): void {}
        };

        // Without Filament's own cleaner, because ours replaces it: the output goes nowhere
        // but through the cleaner below.
        $filled = $renderer->mergeTags($tokens)->toUnsafeHtml();

        // The cleaner cuts anything longer, and a cut inside a character such as ₹ makes
        // it return nothing at all: a blank letter, kept for good. No real letter comes
        // near this, so one that does is refused rather than shortened.
        if (strlen($filled) > self::LongestWording) {
            throw new InvalidArgumentException('A letter longer than '.self::LongestWording.' bytes is refused, not cut short.');
        }

        return $this->onThePage($this->cleaner()->sanitize($filled), $around);
    }

    /**
     * The settlement statement as the page handed to the PDF engine: our own page, never a
     * client's wording, from the rows and the words the exit's page shows (P2), so the two
     * cannot disagree. Every value is escaped by the view.
     *
     * @param  array{letterhead?: string|null, footer?: string|null, signature?: string|null, signed_by?: string, signed_as?: string}  $around
     */
    public function statementPage(ProcessCase $case, array $around = []): string
    {
        $rows = SettlementLine::onTheStatementOf($case);
        $side = fn (string $direction): array => collect($rows)
            ->where('line.direction', $direction)
            ->map(fn (array $row): array => [
                'clearance' => $row['clearance'],
                // As the claim email names it: the reason typed, else the question answered.
                'for' => $row['line']->reason ?? $row['line']->label,
                'amount' => SettlementLine::inRupees($row['line']->amount_paise),
                'disputed' => $row['disputed'],
            ])
            ->values()->all();

        return $this->onThePage(view('statement', [
            'tokens' => $this->tokensFor($case),
            'claimed' => $side(SettlementLine::Recovery),
            'owed' => $side(SettlementLine::Payable),
            'claimedTotal' => SettlementLine::inRupees(SettlementLine::total($rows, SettlementLine::Recovery)),
            'owedTotal' => SettlementLine::inRupees(SettlementLine::total($rows, SettlementLine::Payable)),
            'net' => SettlementLine::netOfClaims($case),
            'gratuityDue' => $case->gratuity_due_at?->format('j F Y'),
        ])->render(), $around);
    }

    /**
     * The Equipment receipt as the page handed to the PDF engine (module 10 step 6, P14): our
     * own page, as the statement is, listing each item's type and tag as the assignment copied
     * them. Every value is escaped by the view.
     *
     * @param  iterable<EmployeeAsset>  $assigned
     * @param  array{letterhead?: string|null, footer?: string|null, signature?: string|null, signed_by?: string, signed_as?: string}  $around
     */
    public function receiptPage(ProcessCase $case, iterable $assigned, array $around = []): string
    {
        return $this->onThePage(view('equipment-receipt', [
            'tokens' => $this->tokensFor($case),
            'items' => collect($assigned)->map(fn (EmployeeAsset $one): array => [
                'type' => $one->asset_type,
                'tag' => (string) $one->identifier,
            ])->all(),
        ])->render(), $around);
    }

    /**
     * Our page around a body that is already safe: the cleaned wording, or our own statement.
     *
     * @param  array{letterhead?: string|null, footer?: string|null, signature?: string|null, signed_by?: string, signed_as?: string}  $around
     */
    private function onThePage(string $body, array $around): string
    {
        return view('letter', [
            'body' => $body,
            'letterhead' => $this->asAnImage($around['letterhead'] ?? null),
            'footer' => $this->asAnImage($around['footer'] ?? null),
            'signature' => $this->asAnImage($around['signature'] ?? null),
            'signedBy' => $around['signed_by'] ?? '',
            'signedAs' => $around['signed_as'] ?? '',
        ])->render();
    }

    /**
     * Draw a page as a PDF, put it on the documents disk, and record it with its SHA-256.
     *
     * ponytail: a row refused after the file is written, or undone with the rest of the
     * answer that issued it, leaves the file behind with nothing naming it. Sweep such files
     * if they are ever found; nothing reads them.
     *
     * @param  string  $kind  one of {@see IssuedDocument}'s kinds
     * @param  string  $page  from {@see self::page()} or {@see self::statementPage()}
     */
    public function issue(ProcessCase $case, string $kind, string $page, User $by): IssuedDocument
    {
        return $this->store($case, $kind, $this->pdf($page), $by);
    }

    /**
     * Put a PDF on the documents disk exactly as given and record it with its SHA-256: one
     * drawn here, or payroll's certificate as uploaded, whose digital signature stays valid
     * only byte for byte (step 5, P21).
     */
    public function store(ProcessCase $case, string $kind, string $pdf, User $by): IssuedDocument
    {
        $disk = (string) config('startx.documents_disk');
        $path = 'issued-documents/'.$case->tenant_id.'/'.Str::random(40).'.pdf';

        if (! Storage::disk($disk)->put($path, $pdf)) {
            throw ProcessRefused::aDocumentCouldNotBeStored(strtolower(IssuedDocument::nameOf($kind)));
        }

        return IssuedDocument::create([
            'case_id' => $case->getKey(),
            'kind' => $kind,
            'disk' => $disk,
            'path' => $path,
            'sha256' => hash('sha256', $pdf),
            'issued_by' => $by->getKey(),
        ]);
    }

    /** The PDF's bytes, drawn from the page. */
    public function pdf(string $page): string
    {
        return Pdf::loadHTML($page)->output();
    }

    /**
     * The wording as it prints, its tokens still in it, for saving. What the letter would
     * drop, such as a centring, a colour, a link or a picture pasted in from elsewhere, is
     * dropped before it is kept, so the editor shows what the leaver is given.
     */
    public function asPrinted(string $wording): string
    {
        return $this->cleaner(keepingTokens: true)->sanitize($wording);
    }

    /**
     * What may survive of the client's wording: text, and the plain structure a letter is
     * laid out with. No attribute at all, so no style, no class and no address of any kind.
     *
     * Anything not named is removed with what it holds, which is what an image, a
     * stylesheet, an SVG or an embedded object should be. The few below that hold the
     * client's own words, a link or a highlight among them, lose the element and keep the
     * words.
     *
     * Keeping the tokens is for the wording as it is saved: each one is an empty span
     * naming it, which the letter fills only when it is drawn.
     */
    private function cleaner(bool $keepingTokens = false): HtmlSanitizer
    {
        $config = new HtmlSanitizerConfig;

        foreach (['p', 'br', 'strong', 'em', 'u', 's', 'sub', 'sup', 'small', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'ul', 'ol', 'li', 'blockquote', 'hr', 'table', 'thead', 'tbody', 'tr', 'th', 'td'] as $element) {
            $config = $config->allowElement($element);
        }

        foreach (['span', 'a', 'div', 'mark', 'code', 'pre', 'details', 'summary'] as $element) {
            $config = $config->blockElement($element);
        }

        if ($keepingTokens) {
            // Nothing cut on the way in: a letter too long to draw is refused when drawn.
            return new HtmlSanitizer($config->allowElement('span', ['data-type', 'data-id'])->withMaxInputLength(-1));
        }

        // Symfony's default cuts anything past 20,000 characters without a word. Ours is
        // Filament's own, and `page()` refuses a letter past it before it gets here.
        return new HtmlSanitizer($config->withMaxInputLength(self::LongestWording));
    }

    /**
     * A picture as part of the page itself, so the engine never opens a file for it.
     *
     * The type is read from the bytes, not from a file name: an SVG is the engine's own
     * documented way to read a file, and it would not care what the upload was called.
     */
    private function asAnImage(?string $bytes): ?string
    {
        if ($bytes === null) {
            return null;
        }

        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        if (! in_array($type, ['image/png', 'image/jpeg'], true)) {
            throw new InvalidArgumentException('A letter\'s picture is a PNG or a JPEG.');
        }

        return 'data:'.$type.';base64,'.base64_encode($bytes);
    }
}
