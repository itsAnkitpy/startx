<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 11 step 3: a helpdesk calls us to say a ticket is closed.
     *
     * **The key it calls with is kept only as its SHA-256**, as a leaver's link is, so nobody who
     * reads this table can call in as the helpdesk. It is shown once, as it is made. Only a
     * helpdesk has one, because only a ticket's close answers a step.
     */
    public function up(): void
    {
        Schema::table('integration_connections', function (Blueprint $table) {
            $table->char('inbound_key_hash', 64)->nullable()->unique();
        });

        DB::statement(
            "alter table integration_connections add constraint integration_connections_key_is_a_helpdesks
               check (inbound_key_hash is null or adapter = 'helpdesk')"
        );
    }

    public function down(): void
    {
        DB::statement('alter table integration_connections drop constraint integration_connections_key_is_a_helpdesks');

        Schema::table('integration_connections', function (Blueprint $table) {
            $table->dropColumn('inbound_key_hash');
        });
    }
};
