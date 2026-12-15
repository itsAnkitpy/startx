<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 step 3, found in its review: what a new ticket's own row says about its close.
     *
     * **Whether its close approves its step** is kept on the ticket as it is raised, from the
     * action that raised it, so a heads-up ticket raised beside it, or one raised as the step
     * finished, is never read as the one the step waits on. **When the helpdesk told us it was
     * closed**, so nothing StartX does later sends a close for a ticket already closed. Both
     * belong to a new ticket only.
     */
    public function up(): void
    {
        Schema::table('integration_attempts', function (Blueprint $table) {
            $table->boolean('approves_when_closed')->default(false);
            $table->timestamp('closed_in_helpdesk_at')->nullable();
        });

        DB::statement(
            "alter table integration_attempts add constraint integration_attempts_only_a_ticket_is_closed
               check (verb = 'ticket.create' or (not approves_when_closed and closed_in_helpdesk_at is null))"
        );
    }

    public function down(): void
    {
        DB::statement('alter table integration_attempts drop constraint integration_attempts_only_a_ticket_is_closed');

        Schema::table('integration_attempts', function (Blueprint $table) {
            $table->dropColumn(['approves_when_closed', 'closed_in_helpdesk_at']);
        });
    }
};
