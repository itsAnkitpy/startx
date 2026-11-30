<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Module 09 step 5: HR uploads the yearly salary tax certificate payroll produced onto a
 * closed exit (P15), and the leaver answers it "Received", as a letter (P17).
 *
 * Both rules that name the kinds are replaced. The refusal to change or remove an issued row
 * is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->kindsAre(
            "'relieving_letter', 'experience_letter', 'settlement_statement', 'tax_certificate'",
            "'relieving_letter', 'experience_letter', 'tax_certificate'",
        );
    }

    public function down(): void
    {
        $this->kindsAre(
            "'relieving_letter', 'experience_letter', 'settlement_statement'",
            "'relieving_letter', 'experience_letter'",
        );
    }

    /**
     * @param  string  $known  every kind the table takes
     * @param  string  $received  the kinds answered only "Received"
     */
    private function kindsAre(string $known, string $received): void
    {
        DB::statement('alter table issued_documents drop constraint issued_documents_kind_known');
        DB::statement("alter table issued_documents add constraint issued_documents_kind_known check (kind in ({$known}))");

        DB::statement('alter table issued_documents drop constraint issued_documents_answer_fits_the_kind');
        DB::statement(
            "alter table issued_documents add constraint issued_documents_answer_fits_the_kind check (
                (answer is null) = (answered_at is null)
                and (reason is null or coalesce(answer = 'refused', false))
                and (answer is null
                     or kind in ({$received}) and answer = 'received'
                     or kind = 'settlement_statement' and answer = 'accepted'
                     or kind = 'settlement_statement' and answer = 'refused' and coalesce(char_length(btrim(reason)), 0) >= 10)
            )"
        );
    }
};
