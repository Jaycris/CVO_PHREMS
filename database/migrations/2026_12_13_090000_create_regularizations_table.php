<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Making somebody Regular, as a decision rather than a dropdown.
 *
 * Regular status is not cosmetic: it decides whether leave is paid or unpaid,
 * and on 1 January it decides who receives a year of credits. It was a field
 * anyone who could edit an employee could change, with no record of who
 * changed it or on what authority. The policy is that management approves it,
 * so the approval is now the thing that exists and the field follows from it.
 *
 * The row survives a decline. "We considered this in October and said not
 * yet" is the answer to a question that gets asked again in January.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regularizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();

            $table->string('status')->default('pending')->index();

            /*
             * What they were before, so an approval can be undone and so a
             * reverted record remembers it had been Regular. Without it, a
             * decline leaves nothing to put back.
             */
            $table->string('previous_status')->nullable();

            // When Regular starts. Usually the day probation ends, which is
            // not the day somebody got round to approving it.
            $table->date('effective_date')->nullable();

            $table->foreignId('recommended_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recommended_at')->nullable();
            $table->text('recommendation_note')->nullable();

            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();

            $table->timestamps();

            $table->index(['employee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('regularizations');
    }
};
