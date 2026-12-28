<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who last saved a draft of a process (module 12 step 2), so that somebody whose save is refused
 * because a colleague saved first is told who to ask. When is the row's own `updated_at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_templates', function (Blueprint $table): void {
            $table->unsignedBigInteger('saved_by')->nullable();

            $table->foreign(['tenant_id', 'saved_by'])->references(['tenant_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        Schema::table('process_templates', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id', 'saved_by']);
            $table->dropColumn('saved_by');
        });
    }
};
