<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who made each version of a process live, and when (module 12 step 1, proposal 15).
 *
 * Stored from the first screen that makes one live, so the history built in step 8 has it for
 * every version since. Both empty on a version made live before this, and nobody named on one
 * made live by our own command.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_templates', function (Blueprint $table): void {
            $table->timestamp('made_live_at')->nullable();
            $table->unsignedBigInteger('made_live_by')->nullable();

            $table->foreign(['tenant_id', 'made_live_by'])->references(['tenant_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        Schema::table('process_templates', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'made_live_by']);
            $table->dropColumn(['made_live_at', 'made_live_by']);
        });
    }
};
