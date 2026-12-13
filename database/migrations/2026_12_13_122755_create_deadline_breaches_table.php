<?php

use App\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each exit that missed its legal deadline for paying, saved by the every-minute pass the
     * moment it notices (module 13 step 2), so a holiday added next year cannot rewrite this
     * year's misses.
     *
     * One row for each step still waiting at that moment, so an exit held up by IT and Finance
     * at once counts against both. A row with no step is an exit that missed with nothing
     * waiting. The leaver's department and whether the exit has since ended are not copied
     * here: the exit already holds both and neither changes (Ankit, 13 December 2026).
     */
    public function up(): void
    {
        Schema::create('deadline_breaches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->unsignedBigInteger('case_id');

            // The step itself rather than its position, so the report can group by its name.
            $table->unsignedBigInteger('step_id')->nullable();

            // The deadline that applied when it was missed. A later one, after the last
            // working day moves, is a miss of its own (Ankit, 13 December 2026).
            $table->date('due_at');

            // Whoever had picked the step up then. Null where nobody had.
            $table->unsignedBigInteger('holder_user_id')->nullable();

            $table->timestamp('detected_at');

            $table->unique(['tenant_id', 'id']);

            $table->foreign(['tenant_id', 'case_id'])
                ->references(['tenant_id', 'id'])->on('cases');
            $table->foreign(['tenant_id', 'step_id'])
                ->references(['tenant_id', 'id'])->on('process_steps');
            $table->foreign(['tenant_id', 'holder_user_id'])
                ->references(['tenant_id', 'id'])->on('users');
        });

        // Saved once for each deadline an exit misses, however many passes see it.
        DB::statement(
            'create unique index deadline_breaches_once_per_deadline
               on deadline_breaches (tenant_id, case_id, due_at, step_id) nulls not distinct'
        );

        Rls::enable('deadline_breaches');
    }

    public function down(): void
    {
        Schema::dropIfExists('deadline_breaches');
    }
};
