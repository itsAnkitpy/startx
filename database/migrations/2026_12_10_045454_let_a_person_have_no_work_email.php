<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module 10.2 step 1: somebody with no work email has a record and never signs in (P1).
 *
 * Empty is stored as null, never as an empty string. The one-address-per-company rule stays:
 * PostgreSQL treats nulls as distinct, so any number of helpers fit under it, where two empty
 * strings would collide.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('work_email')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('work_email')->nullable(false)->change();
        });
    }
};
