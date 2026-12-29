<?php

use App\Models\NotificationTemplate;
use App\Models\Tenant;
use App\Notifications\TemplateCatalogue;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The joining day HR moved an onboarding to, over the one answered on its forms, and the two
     * messages that tell the candidate and whoever is working on it.
     *
     * The late email told everybody "You can answer it yourself", which is untrue once somebody has
     * picked the step up. Only on the rows still in our words: a client who has written their own
     * keeps it. Through the query rather than the model, which would mark the words as theirs.
     */
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table): void {
            $table->date('joining_date_moved_to')->nullable();
        });

        Tenant::query()->get()->each(fn (Tenant $tenant) => TenantContext::run($tenant, function (): void {
            TemplateCatalogue::seed();

            NotificationTemplate::query()
                ->where('key', TemplateCatalogue::StepEscalationManager)
                ->where('reworded', false)
                ->toBase()
                ->update(['body' => TemplateCatalogue::definitionOf(TemplateCatalogue::StepEscalationManager)['body'], 'updated_at' => now()]);
        }));
    }

    /** The wording stays: words a client is reading are not taken back by a rollback. */
    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table): void {
            $table->dropColumn('joining_date_moved_to');
        });
    }
};
