<?php

use App\Authorization\Permission;
use App\Exceptions\ProcessRefused;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\CaseEvent;
use App\Models\IssuedDocument;
use App\Models\LetterSetup;
use App\Models\NotificationDelivery;
use App\Models\ProcessCase;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TemplateCatalogue;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\DocumentLinks;
use App\Process\StepLink;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Module 09 step 5: a document after the exit has closed.
|
| Neha's exit at Vertex closed a year ago and her sign-in is off. Payroll produces her yearly
| salary tax certificate, and Sanjay uploads it on her exit's page. It is stored exactly as
| uploaded, and a fresh link naming only it goes to her personal address. HR can also draw a
| letter again from today's wording, beside the first. Nothing reopens.
*/

beforeEach(function () {
    $this->seed(VertexSeeder::class);

    $this->vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    // What finfo reads as a PDF: payroll's file, whatever it holds.
    $this->certificate = "%PDF-1.7\n% Form 130, tax year 2026-27, digitally signed\n%%EOF\n";
});

/** Neha's exit, closed with her letters a year ago, and her sign-in off since. */
function nehasExitClosedAYearAgo(): ProcessCase
{
    return TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function (): ProcessCase {
        everyDepartmentClearsNeha();
        issueTheLettersOn(nehasExitAtVertex(), 8, vertexsOwn('meera'));
        vertexsOwn('neha')->forceFill(['active' => false])->save();

        test()->travel(1)->year();

        return nehasExitAtVertex();
    });
}

/**
 * The emails that reached Neha's personal address, oldest first, as their text.
 *
 * @return list<string>
 */
function sentToNehasPersonalAddress(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->filter(fn ($sent): bool => $sent->getEnvelope()->getRecipients()[0]->getAddress() === 'neha@personal.example')
        ->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getTextBody())
        ->values()->all();
}

function theLinkIn(string $email): string
{
    preg_match('~/documents/([A-Za-z0-9]{48})~', $email, $found);

    return $found[1];
}

it('stores a certificate uploaded a year after the exit closed byte for byte, and sends it to Neha though her sign-in is off', function () {
    $exit = nehasExitClosedAYearAgo();
    $before = count(sentToNehasPersonalAddress());

    // Livewire throws away an upload a day older than the clock, and this one is read a year on.
    config(['livewire.temporary_file_upload.cleanup' => false]);

    TenantContext::run($this->vertex, function () use ($exit) {
        Livewire::actingAs(vertexsOwn('sanjay'))->test(ViewCase::class, ['record' => $exit->getKey()])
            ->callAction('issueADocument', data: [
                'kind' => IssuedDocument::TaxCertificate,
                'certificate' => UploadedFile::fake()->createWithContent('form-130.pdf', $this->certificate),
            ])
            ->assertHasNoActionErrors()
            ->assertNotified('The yearly salary tax certificate is on its way to Neha Deshpande');

        $certificate = issuedOnNehasExit(IssuedDocument::TaxCertificate);

        expect(Storage::disk($certificate->disk)->get($certificate->path))->toBe($this->certificate)
            ->and($certificate->sha256)->toBe(hash('sha256', $this->certificate))
            ->and($certificate->issued_by)->toBe(vertexsOwn('sanjay')->getKey())
            ->and(nehasExitAtVertex()->state)->toBe(ProcessCase::Closed)
            ->and(vertexsOwn('neha')->active)->toBeFalse()
            ->and(CaseEvent::query()->where('type', DocumentLinks::IssuedEvent)->sole()->actor_id)->toBe(vertexsOwn('sanjay')->getKey())
            // Kept out of the exit's list of changes, which Farhan reads (P20).
            ->and((new CaseHistory)->changesSinceItOpened(nehasExitAtVertex()))->toBe([]);
    });

    $sent = sentToNehasPersonalAddress();

    expect($sent)->toHaveCount($before + 1)
        ->and(end($sent))->toContain('has issued your yearly salary tax certificate.')
        ->not->toContain('relieving letter')
        ->not->toContain('settlement statement');
});

it('lists every document on Neha\'s page from the new link, and takes only Received for the certificate', function () {
    $exit = nehasExitClosedAYearAgo();

    $certificate = TenantContext::run($this->vertex, fn (): IssuedDocument => (new DocumentLinks)
        ->issueAfterClose($exit, IssuedDocument::TaxCertificate, $this->certificate, vertexsOwn('sanjay')));

    $token = theLinkIn(collect(sentToNehasPersonalAddress())->last());
    $answering = atVertexsAddress("documents/{$token}/{$certificate->getKey()}");

    $this->get(atVertexsAddress('documents/'.$token))
        ->assertOk()
        ->assertSeeInOrder(['Relieving letter', 'Experience letter', 'Settlement statement', 'Yearly salary tax certificate']);

    expect($this->get($answering)->streamedContent())->toBe($this->certificate);

    $this->post($answering, ['answer' => 'accepted'])->assertStatus(422);
    $this->post($answering, ['answer' => 'received'])->assertOk();

    TenantContext::run($this->vertex, fn () => expect(issuedOnNehasExit(IssuedDocument::TaxCertificate)->answer)->toBe('received'));
});

it('leaves HR\'s once-a-day fresh link for the same day', function () {
    $exit = nehasExitClosedAYearAgo();

    TenantContext::run($this->vertex, function () use ($exit) {
        $sanjay = vertexsOwn('sanjay');
        $links = new DocumentLinks;

        $links->issueAfterClose($exit, IssuedDocument::TaxCertificate, $this->certificate, $sanjay);
        $links->sendByHand($exit->fresh(), $sanjay);

        expect(NotificationDelivery::query()->where('template_key', TemplateCatalogue::LinkToTheirDocuments)->whereNotNull('triggered_by')->count())->toBe(1);
    });
});

it('draws a letter again from today\'s wording, beside the first, which stays as it was', function () {
    $exit = nehasExitClosedAYearAgo();

    TenantContext::run($this->vertex, function () use ($exit) {
        $first = issuedOnNehasExit(IssuedDocument::RelievingLetter);
        LetterSetup::query()->create(['relieving_letter' => '<p>Neha was relieved, as corrected.</p>']);

        $again = (new DocumentLinks)->issueAfterClose($exit, IssuedDocument::RelievingLetter, null, vertexsOwn('meera'));
        $relieving = IssuedDocument::query()->where('kind', IssuedDocument::RelievingLetter)->orderBy('id')->get();
        $disk = Storage::disk($again->disk);

        expect($relieving->pluck('id')->all())->toBe([$first->getKey(), $again->getKey()])
            ->and($relieving->first()->only('path', 'sha256'))->toBe($first->only('path', 'sha256'))
            ->and(str_starts_with((string) $disk->get($again->path), '%PDF-'))->toBeTrue()
            ->and(hash('sha256', (string) $disk->get($again->path)))->toBe($again->sha256);
    });

    expect(collect(sentToNehasPersonalAddress())->last())->toContain('has issued your relieving letter.')
        ->not->toContain('experience letter');
});

it('tells somebody who issued a letter again of the last answer naming only what they may open', function () {
    $exit = nehasExitClosedAYearAgo();

    $documents = TenantContext::run($this->vertex, function () use ($exit): array {
        // Farhan given issuing after the exit, and still not the money or tax numbers.
        Role::factory()->keyed('issuing', 'Issuing')->withPermissions([Permission::IssueAfterClose])->create()
            ->assignments()->create(['user_id' => vertexsOwn('farhan')->getKey(), 'org_unit_id' => null, 'includes_descendants' => false]);

        $links = new DocumentLinks;
        $links->issueAfterClose($exit, IssuedDocument::TaxCertificate, $this->certificate, vertexsOwn('sanjay'));
        $again = $links->issueAfterClose($exit, IssuedDocument::RelievingLetter, null, vertexsOwn('farhan'));

        return IssuedDocument::query()->orderByRaw('id = ?', [$again->getKey()])->orderBy('id')->get()->all();
    });

    $token = theLinkIn(collect(sentToNehasPersonalAddress())->last());

    foreach ($documents as $document) {
        $this->post(atVertexsAddress("documents/{$token}/{$document->getKey()}"), $document->kind === IssuedDocument::SettlementStatement
            ? ['answer' => 'refused', 'reason' => 'The uniform was returned on my last day.']
            : ['answer' => 'received'])->assertOk();
    }

    $toFarhan = Mail::mailer()->getSymfonyTransport()->messages()
        ->filter(fn ($sent): bool => $sent->getEnvelope()->getRecipients()[0]->getAddress() === 'farhan@vertex.test')
        ->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getTextBody())
        ->last();

    expect($toFarhan)->toContain('Relieving letter: received')
        ->not->toContain('Settlement statement')
        ->not->toContain('uniform')
        ->not->toContain('tax certificate');
});

it('sends no last-answer email to an issuer who may now open none of the documents', function () {
    $exit = nehasExitClosedAYearAgo();

    $documents = TenantContext::run($this->vertex, function () use ($exit): array {
        $certificate = (new DocumentLinks)->issueAfterClose($exit, IssuedDocument::TaxCertificate, $this->certificate, vertexsOwn('sanjay'));

        // Sanjay has since left HR, holding no role at all. Each request asks afresh who may
        // do what; a test's requests share one memory of it unless told to forget.
        vertexsOwn('sanjay')->roleAssignments()->delete();
        app()->forgetScopedInstances();

        // His certificate answered last, so the last answer is his to be told of.
        return IssuedDocument::query()->orderByRaw('id = ?', [$certificate->getKey()])->orderBy('id')->get()->all();
    });

    $token = theLinkIn(collect(sentToNehasPersonalAddress())->last());

    foreach ($documents as $document) {
        $this->post(atVertexsAddress("documents/{$token}/{$document->getKey()}"), [
            'answer' => $document->kind === IssuedDocument::SettlementStatement ? 'accepted' : 'received',
        ])->assertOk();
    }

    TenantContext::run($this->vertex, fn () => expect(IssuedDocument::query()->whereNull('answer')->exists())->toBeFalse()
        ->and(NotificationDelivery::query()->where('template_key', TemplateCatalogue::DocumentsAnsweredIssuer)->exists())->toBeFalse());
});

it('takes a certificate though a picture saved for the letters cannot be read, and refuses a letter then', function () {
    $exit = nehasExitClosedAYearAgo();

    TenantContext::run($this->vertex, function () use ($exit) {
        LetterSetup::query()->create(['signature' => 'letter-pictures/'.$this->vertex->getKey().'/gone.png']);
        $links = new DocumentLinks;

        expect($links->issueAfterClose($exit, IssuedDocument::TaxCertificate, $this->certificate, vertexsOwn('sanjay'))->kind)
            ->toBe(IssuedDocument::TaxCertificate)
            ->and(fn () => $links->issueAfterClose($exit, IssuedDocument::RelievingLetter, null, vertexsOwn('sanjay')))
            ->toThrow(ProcessRefused::class, 'The signature saved on the Letters screen cannot be read');
    });
});

it('opens the certificate only for whoever may see the money and read tax numbers', function () {
    $exit = nehasExitClosedAYearAgo();

    $address = TenantContext::run($this->vertex, fn (): string => atVertexsAddress('issued-documents/'.(new DocumentLinks)
        ->issueAfterClose($exit, IssuedDocument::TaxCertificate, $this->certificate, vertexsOwn('sanjay'))->getKey()));

    [$farhan, $sanjay, $meera] = TenantContext::run($this->vertex, fn (): array => array_map(vertexsOwn(...), ['farhan', 'sanjay', 'meera']));

    $this->actingAs($farhan)->get($address)->assertNotFound();
    $this->actingAs($sanjay)->get($address)->assertOk();
    $this->actingAs($meera)->get($address)->assertOk();
});

it('offers an HR head who cannot read tax numbers the letters and never the certificate', function () {
    $exit = nehasExitClosedAYearAgo();

    TenantContext::run($this->vertex, function () use ($exit) {
        // Meera's HR head role never carries reading tax numbers; her Administrator role now
        // does not either.
        Role::query()->where('key', Role::AdministratorKey)->sole()->permissions()->where('permission', Permission::ViewStatutoryId)->delete();
        $meera = vertexsOwn('meera');

        expect(fn () => (new DocumentLinks)->issueAfterClose($exit, IssuedDocument::TaxCertificate, $this->certificate, $meera))
            ->toThrow(ProcessRefused::class, 'You cannot issue that document to Neha Deshpande.');

        Livewire::actingAs($meera)->test(ViewCase::class, ['record' => $exit->getKey()])
            ->mountAction('issueADocument')
            ->assertFormFieldExists('kind', fn ($field): bool => array_keys($field->getOptions()) === [
                IssuedDocument::RelievingLetter,
                IssuedDocument::ExperienceLetter,
            ]);
    });
});

it('names Neha with her employee code before anything is issued', function () {
    $exit = nehasExitClosedAYearAgo();

    TenantContext::run($this->vertex, function () use ($exit) {
        $said = Livewire::actingAs(vertexsOwn('sanjay'))->test(ViewCase::class, ['record' => $exit->getKey()])
            ->mountAction('issueADocument')
            ->instance()->getMountedAction()->getModalDescription();

        expect($said)->toContain('For Neha Deshpande, employee code '.$exit->subjectEmploymentRecord->employee_code.'.');
    });
});

it('issues nothing on an exit still open or withdrawn', function () {
    TenantContext::run($this->vertex, function () {
        $open = everyDepartmentClearsNeha();
        $meera = vertexsOwn('meera');

        Livewire::actingAs($meera)->test(ViewCase::class, ['record' => $open->getKey()])->assertActionHidden('issueADocument');

        expect(fn () => (new DocumentLinks)->issueAfterClose($open, IssuedDocument::RelievingLetter, null, $meera))
            ->toThrow(ProcessRefused::class, 'only once Neha Deshpande has left');

        (new CaseEngine)->cancel($open, $meera, 'Neha is staying with us after all.');

        Livewire::actingAs($meera)->test(ViewCase::class, ['record' => $open->getKey()])->assertActionHidden('issueADocument');

        expect(fn () => (new DocumentLinks)->issueAfterClose(nehasExitAtVertex(), IssuedDocument::RelievingLetter, null, $meera))
            ->toThrow(ProcessRefused::class, 'A withdrawn exit, or one turned down, takes none.');
    });
});

it('issues nothing on an exit somebody at the company turned down, since Neha never left', function () {
    TenantContext::run($this->vertex, function () {
        $meera = vertexsOwn('meera');
        (new CaseEngine)->decide(nehasExitAtVertex(), 1, 'rejected', $meera, [], 'Neha is staying with us after all.');
        $turnedDown = nehasExitAtVertex();

        expect($turnedDown->state)->toBe(ProcessCase::Closed);

        Livewire::actingAs($meera)->test(ViewCase::class, ['record' => $turnedDown->getKey()])->assertActionHidden('issueADocument');

        expect(fn () => (new DocumentLinks)->issueAfterClose($turnedDown, IssuedDocument::RelievingLetter, null, $meera))
            ->toThrow(ProcessRefused::class, 'A withdrawn exit, or one turned down, takes none.');
    });
});

it('offers the button on an exit Rakesh turned down from his own link, since he still left, from his last working day', function () {
    $this->seed(MeridianSeeder::class);
    $meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
    $atMeridian = fn (string $first): User => User::query()->where('work_email', $first.'@meridian.test')->sole();

    $rakeshs = TenantContext::run($meridian, function () use ($atMeridian): ProcessCase {
        $rakeshs = ProcessCase::query()->where('subject_user_id', $atMeridian('rakesh')->getKey())->latest('id')->firstOrFail();

        (new CaseEngine)->decideThroughALink(basename((new StepLink)->issue($rakeshs, 4)), 'rejected');

        // Closed a week before he leaves: no final letter before the day (finding 24).
        Livewire::actingAs($atMeridian('chandni'))->test(ViewCase::class, ['record' => $rakeshs->getKey()])->assertActionHidden('issueADocument');

        return $rakeshs;
    });

    $this->travelTo(CarbonImmutable::parse($rakeshs->statutory_from->toDateString().' 10:00', $meridian->timezone));

    TenantContext::run($meridian, fn () => Livewire::actingAs($atMeridian('chandni'))
        ->test(ViewCase::class, ['record' => $rakeshs->getKey()])
        ->assertActionVisible('issueADocument'));
});

it('offers the button to nobody without the action, and to nobody on their own exit', function () {
    $exit = nehasExitClosedAYearAgo();

    TenantContext::run($this->vertex, function () use ($exit) {
        // Neha given the action herself, over the whole company.
        Role::factory()->keyed('issuing', 'Issuing')->withPermissions([Permission::ViewPerson, Permission::IssueAfterClose])->create()
            ->assignments()->create(['user_id' => vertexsOwn('neha')->getKey(), 'org_unit_id' => null, 'includes_descendants' => false]);

        Livewire::actingAs(vertexsOwn('farhan'))->test(ViewCase::class, ['record' => $exit->getKey()])->assertActionHidden('issueADocument');
        Livewire::actingAs(vertexsOwn('sanjay'))->test(ViewCase::class, ['record' => $exit->getKey()])->assertActionVisible('issueADocument');

        expect(vertexsOwn('neha')->can('issueAfterClose', $exit))->toBeFalse()
            ->and(fn () => (new DocumentLinks)->issueAfterClose($exit, IssuedDocument::RelievingLetter, null, vertexsOwn('farhan')))
            ->toThrow(ProcessRefused::class, 'You cannot issue that document to Neha Deshpande.');
    });
});

it('refuses a certificate that is not a PDF by its bytes, the statement again, or a leaver with no personal email, storing nothing', function (string $kind, ?string $upload, ?string $email, string $refusal) {
    $exit = nehasExitClosedAYearAgo();

    TenantContext::run($this->vertex, function () use ($exit, $kind, $upload, $email, $refusal) {
        vertexsOwn('neha')->forceFill(['personal_email' => $email])->save();
        $before = IssuedDocument::query()->count();

        expect(fn () => (new DocumentLinks)->issueAfterClose($exit->fresh(), $kind, $upload ?? $this->certificate, vertexsOwn('sanjay')))
            ->toThrow(ProcessRefused::class, $refusal)
            ->and(IssuedDocument::query()->count())->toBe($before)
            ->and(CaseEvent::query()->where('type', DocumentLinks::IssuedEvent)->exists())->toBeFalse();
    });
})->with([
    'a page named as a PDF' => [IssuedDocument::TaxCertificate, '<html><script>alert(1)</script></html>', 'neha@personal.example', 'needs to be the PDF payroll produced'],
    'a picture named as a PDF' => [IssuedDocument::TaxCertificate, "\x89PNG\r\n\x1a\n".str_repeat("\0", 64), 'neha@personal.example', 'needs to be the PDF payroll produced'],
    'a PDF larger than 20 MB' => [IssuedDocument::TaxCertificate, "%PDF-1.7\n".str_repeat('0', 20 * 1024 * 1024), 'neha@personal.example', 'needs to be the PDF payroll produced'],
    'nothing at all' => [IssuedDocument::TaxCertificate, '', 'neha@personal.example', 'needs to be the PDF payroll produced'],
    'the statement again' => [IssuedDocument::SettlementStatement, null, 'neha@personal.example', 'You cannot issue that document'],
    'no personal email' => [IssuedDocument::TaxCertificate, null, null, 'There is no personal email address recorded for Neha Deshpande'],
]);

it('refuses the certificate accepted, at the database', function () {
    $exit = nehasExitClosedAYearAgo();

    TenantContext::run($this->vertex, function () use ($exit) {
        $certificate = (new DocumentLinks)->issueAfterClose($exit, IssuedDocument::TaxCertificate, $this->certificate, vertexsOwn('sanjay'));

        // Received is taken through her link, above.
        expect(fn () => $certificate->forceFill(['answer' => 'accepted', 'answered_at' => now()])->save())
            ->toThrow(QueryException::class, 'issued_documents_answer_fits_the_kind');
    });
});

it('gives existing administrators and HR heads the action, and no other role', function () {
    TenantContext::run($this->vertex, fn () => Role::query()->get()->each(fn (Role $role) => $role->permissions()->where('permission', Permission::IssueAfterClose)->delete()));

    (require database_path('migrations/2026_11_29_175746_grant_issuing_a_document_after_the_exit.php'))->up();

    TenantContext::run($this->vertex, function () {
        expect(Role::query()->whereHas('permissions', fn ($query) => $query->where('permission', Permission::IssueAfterClose))->pluck('key')->all())
            ->toEqualCanonicalizing([Role::AdministratorKey, 'hr_head']);
    });
});
