<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 step 2: a helpdesk, asked to open a ticket and later to close it.
     *
     * **A helpdesk connection signs in and says how its tool lays out a ticket.** The sign-in is
     * kept encrypted, as the address is. The ticket settings are one block the screen checks
     * when it saves them: what a new ticket looks like, where its number sits in the reply, and
     * how a ticket is closed. The step's action gives only the words, so changing helpdesk is an
     * edit here and no process changes. Only a helpdesk has either, so a sign-in never goes
     * with a post to a channel.
     *
     * **A call now says what it was** (a post, a new ticket, or a close), keeps the number the
     * helpdesk gave a new ticket, and a close names the new ticket it closes. A ticket is closed
     * once, so no two closes name the same one.
     */
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            // Encrypted by the model, so text, as the address is.
            $table->text('credentials')->nullable();
            $table->jsonb('ticket_settings')->nullable();
        });

        DB::statement('alter table integration_connections drop constraint integration_connections_is_a_connection');
        DB::statement(
            "alter table integration_connections add constraint integration_connections_is_a_connection
               check (key ~ '^[a-z0-9]+(-[a-z0-9]+)*$' and btrim(name) <> ''
                  and adapter in ('slack', 'teams', 'webhook', 'helpdesk')
                  and (adapter = 'helpdesk') = (credentials is not null)
                  and (adapter = 'helpdesk') = (ticket_settings is not null))"
        );

        Schema::table('integration_attempts', function (Blueprint $table) {
            // Every call so far was a post; from here on each one says what it is.
            $table->string('verb')->default('webhook.post');
            $table->string('ticket_number')->nullable();
            $table->unsignedBigInteger('closes_attempt_id')->nullable()->unique();

            $table->foreign(['tenant_id', 'closes_attempt_id'])
                ->references(['tenant_id', 'id'])->on('integration_attempts');
        });

        DB::statement('alter table integration_attempts alter column verb drop default');
        DB::statement(
            "alter table integration_attempts add constraint integration_attempts_says_what_it_was
               check (verb in ('webhook.post', 'ticket.create', 'ticket.close')
                  and (verb = 'ticket.close') = (closes_attempt_id is not null)
                  and (verb = 'ticket.create' or ticket_number is null))"
        );
    }

    public function down(): void
    {
        DB::statement('alter table integration_attempts drop constraint integration_attempts_says_what_it_was');

        Schema::table('integration_attempts', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'closes_attempt_id']);
            $table->dropColumn(['verb', 'ticket_number', 'closes_attempt_id']);
        });

        DB::statement('alter table integration_connections drop constraint integration_connections_is_a_connection');
        DB::statement(
            "alter table integration_connections add constraint integration_connections_is_a_connection
               check (key ~ '^[a-z0-9]+(-[a-z0-9]+)*$' and btrim(name) <> ''
                  and adapter in ('slack', 'teams', 'webhook'))"
        );

        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropColumn(['credentials', 'ticket_settings']);
        });
    }
};
