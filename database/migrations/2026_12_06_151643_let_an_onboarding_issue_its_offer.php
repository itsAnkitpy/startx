<?php

use App\Models\NotificationTemplate;
use App\Models\Tenant;
use App\Notifications\TemplateCatalogue;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module 10 step 3: HR issues a candidate's offer letter (P7), and the candidate accepts it, or
 * declines it with a reason of at least ten characters, through their step's own link (P6).
 *
 * The answer is kept on the issued row as a leaver's is, so a declined offer stays on record
 * beside the revised one with its reason. Both rules that name the kinds are replaced. The
 * refusal to change or remove an issued row is untouched. The wording rolled out here stays
 * on a rollback, as words a client is reading are not taken back.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Named as the letter kind is, so the kind is the column. Empty is the starter wording.
        Schema::table('letter_setups', function (Blueprint $table): void {
            $table->text('offer_letter')->nullable();
        });

        $this->kindsAre(
            "'relieving_letter', 'experience_letter', 'settlement_statement', 'tax_certificate', 'offer_letter'",
            "or kind = 'offer_letter' and answer = 'accepted'
             or kind = 'offer_letter' and answer = 'declined' and coalesce(char_length(btrim(reason)), 0) >= 10",
        );

        // "It is your turn" says who sent a step back, or declined the offer it issued, and
        // why. Only on the rows still in our words: a client who has written their own keeps
        // it. Through the query rather than the model, which would mark the words as theirs.
        Tenant::query()->get()->each(fn (Tenant $tenant) => TenantContext::run($tenant, function (): void {
            $ours = TemplateCatalogue::definitionOf(TemplateCatalogue::StepAvailableHolder);

            NotificationTemplate::query()
                ->where('key', TemplateCatalogue::StepAvailableHolder)
                ->where('reworded', false)
                ->toBase()
                ->update(['body' => $ours['body'], 'updated_at' => now()]);
        }));
    }

    public function down(): void
    {
        $this->kindsAre("'relieving_letter', 'experience_letter', 'settlement_statement', 'tax_certificate'", '');

        Schema::table('letter_setups', function (Blueprint $table): void {
            $table->dropColumn('offer_letter');
        });
    }

    /**
     * @param  string  $known  every kind the table takes
     * @param  string  $offer  the answers an offer takes, or nothing
     */
    private function kindsAre(string $known, string $offer): void
    {
        DB::statement('alter table issued_documents drop constraint issued_documents_kind_known');
        DB::statement("alter table issued_documents add constraint issued_documents_kind_known check (kind in ({$known}))");

        DB::statement('alter table issued_documents drop constraint issued_documents_answer_fits_the_kind');
        DB::statement(
            "alter table issued_documents add constraint issued_documents_answer_fits_the_kind check (
                (answer is null) = (answered_at is null)
                and (reason is null or coalesce(answer in ('refused', 'declined'), false))
                and (answer is null
                     or kind in ('relieving_letter', 'experience_letter', 'tax_certificate') and answer = 'received'
                     or kind = 'settlement_statement' and answer = 'accepted'
                     or kind = 'settlement_statement' and answer = 'refused' and coalesce(char_length(btrim(reason)), 0) >= 10
                     {$offer})
            )"
        );
    }
};
