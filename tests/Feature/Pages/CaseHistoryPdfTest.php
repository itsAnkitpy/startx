<?php

use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\ProcessCase;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DrawnPdf;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Module 13 step 3: the case's history as a PDF, downloaded from the case's own page.
|
| Run against Neha's exit at Vertex, finished: every clearance answered with the money module
| 08 worked out by hand, then her letters issued on her last working day. What reaches the PDF
| engine is read as the HTML handed to it, as the letters' tests do; no PDF reader is installed.
*/

beforeEach(function () {
    $this->seed(VertexSeeder::class);

    $this->vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    Storage::fake(config('startx.documents_disk'));
});

/** Neha's exit, cleared by every department and finished by her letters going out. */
function nehasExitFinished(): ProcessCase
{
    everyDepartmentClearsNeha();
    test()->travelTo(onNehasLastWorkingDay());

    (new CaseEngine)->decide(nehasExitAtVertex(), 8, 'approved', vertexsOwn('meera'));

    return nehasExitAtVertex();
}

/** What reaches the PDF engine when somebody downloads a case's history, as a reader of it sees it. */
function theHistoryAsItPrints(ProcessCase $case, User $reader): string
{
    $page = null;

    $drawn = Mockery::mock(DrawnPdf::class);
    $drawn->shouldReceive('output')->andReturn('%PDF-history');

    Pdf::shouldReceive('loadHTML')->once()->andReturnUsing(function (string $html) use (&$page, $drawn): DrawnPdf {
        $page = $html;

        return $drawn;
    });

    Livewire::actingAs($reader)->test(ViewCase::class, ['record' => $case->getKey()])
        ->callAction('downloadAsPdf')
        ->assertFileDownloaded('case-'.$case->number.'.pdf', '%PDF-history');

    // Each cell its own word, and the style sheet left out, as a reader sees the page.
    $text = preg_replace(['~<style>.*</style>~s', '~<[^>]+>~'], ' ', $page);

    return preg_replace('/\s+/', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5));
}

it('gives Meera the finished exit as a PDF, section by section in the page\'s own words', function () {
    TenantContext::run($this->vertex, function () {
        $nehas = nehasExitFinished();
        $printed = theHistoryAsItPrints($nehas, vertexsOwn('meera'));

        expect($printed)->toContain('#'.$nehas->number.' · '.(new CaseHistory)->whatItIsAbout($nehas))
            ->toContain('Downloaded by Meera')
            ->toContain('State Finished')
            ->toContain('Last working day '.$nehas->statutory_from->format('j F Y'));

        // Every step's line, as the page says it, in the process's order.
        $lines = collect((new CaseHistory)->stepByStep($nehas))->map(fn (array $step): array => [$step['sequence'].'. '.$step['name'], $step['said']]);

        expect($lines)->toHaveCount(8)
            ->and($printed)->toMatch('~'.$lines->flatten()->map(fn (string $line): string => preg_quote($line, '~'))->join('.*').'~');

        // Then the money, the documents and the messages, in the page's order.
        expect($printed)->toMatch('~Step by step.*Settlement Every amount a clearance has claimed.*Salary advance.*₹2,000\.10.*Net of claims.*Documents issued.*Settlement statement.*What we sent about this case.*A claim has been raised against you~');
    });
});

it('keeps Neha\'s money out of the PDF Farhan downloads, as her page keeps it from him', function () {
    TenantContext::run($this->vertex, function () {
        $nehas = nehasExitFinished();
        $farhans = theHistoryAsItPrints($nehas, vertexsOwn('farhan'));

        // Farhan clears IT on her exit, so her page opens for him with every step on it.
        expect($farhans)->toContain('Step by step')
            ->toContain('What we sent about this case')
            ->not->toContain('Every amount a clearance has claimed')
            ->not->toContain('₹')
            ->not->toContain('Salary advance')
            ->not->toContain('Net of claims')
            ->not->toContain('Settlement statement')
            ->not->toContain('A claim has been raised against you');

        // Sanjay, who may see the money, gets all of it.
        expect(theHistoryAsItPrints($nehas, vertexsOwn('sanjay')))
            ->toContain('Every amount a clearance has claimed')
            ->toContain('₹2,000.10')
            ->toContain('A claim has been raised against you');
    });
});

it('draws no PDF of a case for somebody at another company, or somebody the case is kept from', function () {
    $this->seed(MeridianSeeder::class);
    $meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    [$anjali, $deepaks] = TenantContext::run($meridian, fn (): array => [
        User::query()->where('work_email', 'anjali@meridian.test')->sole(),
        ProcessCase::query()->whereRelation('subject', 'work_email', 'deepak@meridian.test')->sole(),
    ]);

    Pdf::shouldReceive('loadHTML')->never();

    // Meera is Vertex's head of people; Anjali holds no role and sees only what she raised.
    TenantContext::run($this->vertex, fn () => expect(fn () => Livewire::actingAs(vertexsOwn('meera'))
        ->test(ViewCase::class, ['record' => $deepaks->getKey()])
        ->callAction('downloadAsPdf'))->toThrow(ModelNotFoundException::class));

    TenantContext::run($meridian, fn () => expect(fn () => Livewire::actingAs($anjali)
        ->test(ViewCase::class, ['record' => $deepaks->getKey()])
        ->callAction('downloadAsPdf'))->toThrow(ModelNotFoundException::class));
});

it('draws a real PDF of the finished exit', function () {
    TenantContext::run($this->vertex, function () {
        $nehas = nehasExitFinished();

        $download = Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => $nehas->getKey()])
            ->callAction('downloadAsPdf')
            ->assertFileDownloaded('case-'.$nehas->number.'.pdf');

        expect(base64_decode(data_get($download->effects, 'download.content')))->toStartWith('%PDF-');
    });
});
