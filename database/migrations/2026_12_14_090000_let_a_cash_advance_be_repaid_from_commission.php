<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a cash advance be repaid out of commission instead of salary.
 *
 * Sales agents asked for this: their salary is often the smaller half of
 * their pay, so ₱10,000 over two cutoffs swallows most of a take-home that
 * the same month's commission would cover comfortably.
 *
 * Deliberately not a CommissionAdvance. The agreed behaviour is that payroll
 * makes up whatever a lean commission run could not cover, and that only
 * works if both sides collect against one balance — two records cannot see
 * each other, and the agent would be charged twice for the same instalment.
 *
 * So cash_advance_payments grows a second shape: a repayment is now taken
 * either from a payslip or from a commission slip, never both, and the
 * balance is still the principal less every payment of either kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_advances', function (Blueprint $table) {
            $table->string('repay_from')->default('payroll')->after('deduction_plan');
        });

        /*
         * The payslip columns were required when a payslip was the only place
         * a repayment could come from. SQLite cannot alter a column in place,
         * so the whole table is rebuilt there; MySQL takes the change directly.
         */
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            $this->rebuildPaymentsForSqlite();

            return;
        }

        Schema::table('cash_advance_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('commission_run_id')->nullable()->after('payslip_id')->index();
            $table->unsignedBigInteger('commission_slip_id')->nullable()->after('commission_run_id')->index();

            // Same guarantee as the payslip pair: recomputing a commission run
            // twice must not charge the agent twice.
            $table->unique(['cash_advance_id', 'commission_slip_id']);
        });

        Schema::table('cash_advance_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('payroll_run_id')->nullable()->change();
            $table->unsignedBigInteger('payslip_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('cash_advances', function (Blueprint $table) {
            $table->dropColumn('repay_from');
        });

        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('cash_advance_payments', function (Blueprint $table) {
            $table->dropUnique(['cash_advance_id', 'commission_slip_id']);
            $table->dropColumn(['commission_run_id', 'commission_slip_id']);
        });
    }

    /**
     * SQLite keeps a renamed table's indexes, under their original names, so
     * they have to go before the new table can claim them. Spelled out rather
     * than left to change(), which rebuilds through a temporary copy and drops
     * the unique pairs this table depends on for idempotent recomputes.
     */
    protected function rebuildPaymentsForSqlite(): void
    {
        Schema::rename('cash_advance_payments', 'cash_advance_payments_old');

        foreach ([
            'cash_advance_payments_payroll_run_id_index',
            'cash_advance_payments_payslip_id_index',
            'cash_advance_payments_cash_advance_id_payslip_id_unique',
        ] as $index) {
            DB::statement('DROP INDEX IF EXISTS "' . $index . '"');
        }

        Schema::create('cash_advance_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_advance_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('payroll_run_id')->nullable()->index();
            $table->unsignedBigInteger('payslip_id')->nullable()->index();
            $table->unsignedBigInteger('commission_run_id')->nullable()->index();
            $table->unsignedBigInteger('commission_slip_id')->nullable()->index();
            $table->decimal('amount', 12, 2);
            $table->date('paid_on');
            $table->timestamps();

            $table->unique(['cash_advance_id', 'payslip_id']);
            $table->unique(['cash_advance_id', 'commission_slip_id']);
        });

        DB::statement(
            'INSERT INTO cash_advance_payments (id, cash_advance_id, payroll_run_id, payslip_id, amount, paid_on, created_at, updated_at)
             SELECT id, cash_advance_id, payroll_run_id, payslip_id, amount, paid_on, created_at, updated_at
             FROM cash_advance_payments_old'
        );

        Schema::drop('cash_advance_payments_old');
    }
};
