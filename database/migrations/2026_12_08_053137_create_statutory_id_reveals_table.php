<?php

use App\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module 10 step 5: one row each time somebody is shown a whole tax or bank number, kept for
 * good (the DPDP Rules 2025, rule 6(1)(c), ask for logs of who reads personal data).
 *
 * The number looked at is named by its id with no key on it, because removing a wrong number
 * must not take away who looked at it. Whose number it was and what kind are kept beside it,
 * so the row still says what was looked at once the number is gone.
 *
 * The database refuses to change or remove a row, as it does for an issued document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statutory_id_reveals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->unsignedBigInteger('employee_statutory_id');
            $table->unsignedBigInteger('user_id');
            $table->string('type');
            $table->unsignedBigInteger('looked_by');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users');
            $table->foreign(['tenant_id', 'looked_by'])->references(['tenant_id', 'id'])->on('users');
            $table->index(['tenant_id', 'employee_statutory_id']);
        });

        DB::statement(<<<'SQL'
            create or replace function statutory_id_reveals_are_kept() returns trigger as $$
            begin
                raise exception 'statutory_id_reveals keeps who looked; % refused.', lower(tg_op);
            end;
            $$ language plpgsql
            SQL);

        DB::statement(
            'create trigger statutory_id_reveals_refuse_change before update or delete on statutory_id_reveals
               for each row execute function statutory_id_reveals_are_kept()'
        );

        DB::statement(
            'create trigger statutory_id_reveals_refuse_truncate before truncate on statutory_id_reveals
               for each statement execute function statutory_id_reveals_are_kept()'
        );

        Rls::enable('statutory_id_reveals');
    }

    public function down(): void
    {
        Schema::dropIfExists('statutory_id_reveals');
        DB::statement('drop function if exists statutory_id_reveals_are_kept()');
    }
};
