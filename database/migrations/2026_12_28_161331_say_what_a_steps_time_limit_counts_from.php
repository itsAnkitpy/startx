<?php

use App\Models\NotificationTemplate;
use App\Models\Tenant;
use App\Notifications\TemplateCatalogue;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a step's time limit counts from (module 12 step 5): the moment the step opens, or so
     * many working days before or after the day the case is about, which is the joining day on an
     * onboarding and the last working day on an exit.
     *
     * Every limit already stored counts from when its step opens, and goes on doing so. Only a
     * limit against a day may be zero, which is that day itself, and it is whole working days,
     * stored as twenty-four hours each like any other.
     *
     * The email about a changed last working day now names the open steps whose limit moved with
     * it. Only on the rows still in our words: a client who has written their own keeps it.
     * Through the query rather than the model, which would mark the words as theirs.
     */
    public function up(): void
    {
        Schema::table('process_steps', function (Blueprint $table): void {
            $table->string('sla_from')->default('opening');
        });

        DB::statement('alter table process_steps drop constraint process_steps_target_is_positive');

        DB::statement(
            "alter table process_steps add constraint process_steps_target_is_positive
               check (sla_hours is null or sla_hours > 0 or (sla_hours = 0 and sla_from <> 'opening'))"
        );

        DB::statement(
            "alter table process_steps add constraint process_steps_target_counts_from_known
               check (sla_from = 'opening'
                      or (sla_from in ('before', 'after') and sla_hours is not null and sla_hours % 24 = 0))"
        );

        Tenant::query()->get()->each(fn (Tenant $tenant) => TenantContext::run($tenant, fn () => NotificationTemplate::query()
            ->where('key', TemplateCatalogue::LastDayMovedWorkingOnIt)
            ->where('reworded', false)
            ->toBase()
            ->update(['body' => TemplateCatalogue::definitionOf(TemplateCatalogue::LastDayMovedWorkingOnIt)['body'], 'updated_at' => now()])));
    }

    /** The wording stays: words a client is reading are not taken back by a rollback. */
    public function down(): void
    {
        DB::statement('alter table process_steps drop constraint process_steps_target_counts_from_known');
        DB::statement('alter table process_steps drop constraint process_steps_target_is_positive');

        Schema::table('process_steps', function (Blueprint $table): void {
            $table->dropColumn('sla_from');
        });

        DB::statement(
            'alter table process_steps add constraint process_steps_target_is_positive
               check (sla_hours is null or sla_hours > 0)'
        );
    }
};
