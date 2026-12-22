<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the December thirteenth month run already handed this leaver.
     *
     * A settlement counts the whole year, so somebody who leaves after the
     * December run was paid had most of their year counted twice. Taking it
     * off is the fix; recording how much was taken off is what lets the
     * statement explain itself.
     *
     * Without it a settlement showing nothing for the thirteenth month is
     * indistinguishable from one withheld for short service, and the slip
     * would tell a leaver they were under the service minimum when in fact
     * they had already been paid in full.
     */
    public function up(): void
    {
        Schema::table('final_pays', function (Blueprint $table) {
            $table->decimal('thirteenth_month_already_paid', 12, 2)
                ->default(0)
                ->after('thirteenth_month');
        });
    }

    public function down(): void
    {
        Schema::table('final_pays', function (Blueprint $table) {
            $table->dropColumn('thirteenth_month_already_paid');
        });
    }
};
