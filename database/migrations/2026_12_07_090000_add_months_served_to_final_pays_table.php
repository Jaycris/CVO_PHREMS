<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How long they served, saved on the settlement.
 *
 * From December 2026 a leaver earns a pro-rated thirteenth month only after
 * a minimum number of months. A settlement showing nothing against that line
 * needs to say why, or the first question is whether it was forgotten — and
 * the answer cannot be worked out later from a hire date that a rehire may
 * since have moved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('final_pays', function (Blueprint $table) {
            $table->unsignedSmallInteger('months_served')->nullable()->after('for_year');
        });
    }

    public function down(): void
    {
        Schema::table('final_pays', function (Blueprint $table) {
            $table->dropColumn('months_served');
        });
    }
};
