<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Starting an onboarding, module 10 step 2 (P2).
 *
 * **The hiring request an onboarding was started from**, so a start can be refused once the
 * request's positions are all taken, counting the onboardings already started against it.
 * Null on every other case. The key carries the company beside the request, so the database
 * refuses an onboarding pointing at another company's request whatever wrote it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->unsignedBigInteger('hiring_request_id')->nullable()->after('template_id');

            $table->foreign(['tenant_id', 'hiring_request_id'])->references(['tenant_id', 'id'])->on('cases');
            $table->index('hiring_request_id');
        });
    }

    public function down(): void
    {
        Schema::table('cases', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'hiring_request_id']);
            $table->dropColumn('hiring_request_id');
        });
    }
};
