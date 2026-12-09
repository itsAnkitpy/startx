<?php

use App\Models\FormField;
use App\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module 10 step 6: the equipment a team role keeps (P17), ticked on an onboarding's get-ready
 * step, and assigned to the person.
 *
 * An item is free, set aside or with somebody, read from its assignments and its one "set aside
 * for" mark, never stored as a status (P13, finding 19). Set aside counts only while that
 * onboarding is open, so a cancelled or turned-down one frees its items with no write (P18).
 *
 * An assignment copies the item's type and tag and points at it (P21): removing a free item
 * from the list empties only that pointer, and the person's record still says what they had.
 * The database refuses a second open assignment of one item (P19), and one tag per company
 * however it is capitalised (P20).
 *
 * The Equipment receipt joins the issued kinds, answered "Received" (P14), and the question
 * kind joins the closed list. Both rules naming the kinds are replaced; the type rule is read
 * from the list as it was when the forms table was made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->unsignedBigInteger('role_id');
            $table->string('asset_type');
            $table->string('tag');
            $table->unsignedBigInteger('set_aside_for')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles');
            $table->foreign(['tenant_id', 'set_aside_for'])->references(['tenant_id', 'id'])->on('cases');
            $table->index(['tenant_id', 'role_id']);
        });

        DB::statement('create unique index equipment_items_one_tag_per_company on equipment_items (tenant_id, lower(tag))');

        DB::statement(
            "alter table equipment_items add constraint equipment_items_words_not_blank_or_padded
               check (tag = btrim(tag) and tag <> '' and asset_type = btrim(asset_type) and asset_type <> '')"
        );

        Rls::enable('equipment_items');

        Schema::table('employee_assets', function (Blueprint $table): void {
            $table->unsignedBigInteger('item_id')->nullable();
        });

        // Only the pointer is emptied when an item is removed, never the company.
        DB::statement(
            'alter table employee_assets add constraint employee_assets_item_id_foreign
               foreign key (tenant_id, item_id) references equipment_items (tenant_id, id) on delete set null (item_id)'
        );

        DB::statement(
            'create unique index employee_assets_one_open_assignment_per_item
               on employee_assets (item_id) where returned_at is null'
        );

        $this->kindsAre(
            "'relieving_letter', 'experience_letter', 'settlement_statement', 'tax_certificate', 'offer_letter', 'appointment_letter', 'equipment_receipt'",
            "'relieving_letter', 'experience_letter', 'tax_certificate', 'appointment_letter', 'equipment_receipt'",
        );

        $this->questionKindsAre(FormField::Types);
    }

    public function down(): void
    {
        $this->questionKindsAre(array_values(array_diff(FormField::Types, [FormField::Equipment])));

        $this->kindsAre(
            "'relieving_letter', 'experience_letter', 'settlement_statement', 'tax_certificate', 'offer_letter', 'appointment_letter'",
            "'relieving_letter', 'experience_letter', 'tax_certificate', 'appointment_letter'",
        );

        Schema::table('employee_assets', function (Blueprint $table): void {
            $table->dropColumn('item_id');
        });

        Schema::dropIfExists('equipment_items');
    }

    /**
     * @param  list<string>  $types
     */
    private function questionKindsAre(array $types): void
    {
        DB::statement('alter table form_fields drop constraint form_fields_type_known');
        DB::statement(sprintf(
            "alter table form_fields add constraint form_fields_type_known check (type in ('%s'))",
            implode("', '", $types),
        ));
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
