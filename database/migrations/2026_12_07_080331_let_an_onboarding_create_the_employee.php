<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module 10 step 4: HR issues the candidate's appointment letter, which the candidate answers
 * "Received" through the documents link (P7), and the onboarding's last step creates the
 * person (P8).
 *
 * Both rules that name the issued kinds are replaced, as step 3's were for the offer. An
 * employee code now belongs to one person at a company: two people's rows that are true
 * today never carry the same code. The work address was already one per company.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Named as the letter kind is, so the kind is the column. Empty is the starter wording.
        Schema::table('letter_setups', function (Blueprint $table): void {
            $table->text('appointment_letter')->nullable();
        });

        $this->kindsAre(
            "'relieving_letter', 'experience_letter', 'settlement_statement', 'tax_certificate', 'offer_letter', 'appointment_letter'",
            "'relieving_letter', 'experience_letter', 'tax_certificate', 'appointment_letter'",
        );

        // One open row per person already, so this is one code per person. A leaver keeps
        // their last row open, so a former employee's code stays theirs too. A code changed
        // on a later row frees the old one, which only a closed row still carries.
        DB::statement(
            'create unique index employment_records_one_person_per_code
               on employment_records (tenant_id, employee_code)
              where effective_to is null and withdrawn_at is null and employee_code is not null'
        );
    }

    public function down(): void
    {
        DB::statement('drop index employment_records_one_person_per_code');

        $this->kindsAre(
            "'relieving_letter', 'experience_letter', 'settlement_statement', 'tax_certificate', 'offer_letter'",
            "'relieving_letter', 'experience_letter', 'tax_certificate'",
        );

        Schema::table('letter_setups', function (Blueprint $table): void {
            $table->dropColumn('appointment_letter');
        });
    }

    /**
     * @param  string  $known  every kind the table takes
     * @param  string  $received  the kinds that are only received
     */
    private function kindsAre(string $known, string $received): void
    {
        DB::statement('alter table issued_documents drop constraint issued_documents_kind_known');
        DB::statement("alter table issued_documents add constraint issued_documents_kind_known check (kind in ({$known}))");

        DB::statement('alter table issued_documents drop constraint issued_documents_answer_fits_the_kind');
        DB::statement(
            "alter table issued_documents add constraint issued_documents_answer_fits_the_kind check (
                (answer is null) = (answered_at is null)
                and (reason is null or coalesce(answer in ('refused', 'declined'), false))
                and (answer is null
                     or kind in ({$received}) and answer = 'received'
                     or kind = 'settlement_statement' and answer = 'accepted'
                     or kind = 'settlement_statement' and answer = 'refused' and coalesce(char_length(btrim(reason)), 0) >= 10
                     or kind = 'offer_letter' and answer = 'accepted'
                     or kind = 'offer_letter' and answer = 'declined' and coalesce(char_length(btrim(reason)), 0) >= 10)
            )"
        );
    }
};
