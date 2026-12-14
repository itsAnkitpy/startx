<?php

use App\Tenancy\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 step 1: a company's connections to its other tools, and every call made to one.
     *
     * **A connection holds the address the company pasted, encrypted whole**, because a Slack or
     * Teams address is itself the secret: whoever has it can post to the channel. Its kind says
     * which message shape goes to it. Not here yet, each with the step that needs it: a
     * separate base address, credentials and a field map (step 2, tickets), and switching a
     * connection off or showing when it last worked (when a client asks).
     *
     * **A call is saved in the same write as the answer that owes it**, and the every-minute
     * pass sends it (the outbox). One row for each call rather than for each try: the row
     * counts its tries and keeps what came back last, as a message tried again does. The key
     * goes on every try, so a tool that checks it drops a repeat. The step is named by its
     * number, never by a step row, for the reason the message log gives: a step nobody has
     * touched has no row. Not here: the action's verb, until a second one exists (step 2), and
     * a separate "given up at", which the state and the time of the last try already say.
     */
    public function up(): void
    {
        Schema::create('integration_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();

            // The name a step's action uses, such as `hr-channel`. Never changes once saved,
            // because the company's process names it.
            $table->string('key');
            $table->string('name');
            $table->string('adapter');

            // Encrypted by the model, so longer than anything pasted.
            $table->text('address');

            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'key']);
        });

        DB::statement(
            "alter table integration_connections add constraint integration_connections_is_a_connection
               check (key ~ '^[a-z0-9]+(-[a-z0-9]+)*$' and btrim(name) <> ''
                  and adapter in ('slack', 'teams', 'webhook'))"
        );

        Rls::enable('integration_connections');

        Schema::create('integration_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained();
            $table->unsignedBigInteger('case_id');
            $table->unsignedSmallInteger('step_sequence');
            $table->unsignedBigInteger('connection_id');

            $table->uuid('idempotency_key')->unique();

            // The words, as filled in when the call was owed, and the Standard Webhooks
            // envelope that carries them. Each try puts them in the shape the connection takes
            // then, so a kind corrected after a refusal is sent right. Neither holds the address.
            $table->text('message');
            $table->jsonb('request_payload');

            // What came back on the last try. A try that got no answer has no status, and says
            // why in the body, with the address taken out.
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('response_body')->nullable();

            $table->string('status');
            $table->unsignedSmallInteger('attempt_no')->default(0);
            $table->timestamp('attempted_at')->nullable();

            $table->timestamps();

            $table->unique(['tenant_id', 'id']);

            $table->foreign(['tenant_id', 'case_id'])
                ->references(['tenant_id', 'id'])->on('cases');
            $table->foreign(['tenant_id', 'connection_id'])
                ->references(['tenant_id', 'id'])->on('integration_connections');

            // What the case's own page reads.
            $table->index(['tenant_id', 'case_id']);
        });

        DB::statement(
            "alter table integration_attempts add constraint integration_attempts_is_a_call
               check (btrim(message) <> ''
                  and status in ('waiting', 'sent', 'failed', 'undelivered'))"
        );

        // What the every-minute pass reads: the few calls still to send.
        DB::statement("create index integration_attempts_owed
            on integration_attempts (tenant_id) where status in ('waiting', 'failed')");

        Rls::enable('integration_attempts');
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_attempts');
        Schema::dropIfExists('integration_connections');
    }
};
