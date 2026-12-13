<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 10.2 step 3: somebody with no personal email goes through their documents with HR at
 * the desk (D2). That page went to no address, and names whoever opened it, so their answers
 * are recorded as given with that person, as a step filled in with them is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_links', function (Blueprint $table) {
            $table->string('sent_to')->nullable()->change();
            $table->unsignedBigInteger('filled_in_by')->nullable();

            $table->foreign(['tenant_id', 'filled_in_by'])->references(['tenant_id', 'id'])->on('users');
        });
    }

    public function down(): void
    {
        Schema::table('document_links', function (Blueprint $table) {
            $table->dropForeign(['tenant_id', 'filled_in_by']);
            $table->dropColumn('filled_in_by');
            $table->string('sent_to')->nullable(false)->change();
        });
    }
};
