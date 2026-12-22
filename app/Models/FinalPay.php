<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The settlement for somebody who has left.
 *
 * Held by default: nothing is paid until clearance is signed off, which is the
 * company's rule and the reason this is a record rather than a calculation
 * somebody does once and forgets.
 */
class FinalPay extends Model
{
    public const HELD = 'held';

    public const CLEARED = 'cleared';

    public const RELEASED = 'released';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'employee_id', 'separation_date', 'for_year', 'months_served',
        'unpaid_from', 'unpaid_days', 'unpaid_salary',
        'unpaid_night_differential', 'unpaid_overtime', 'expected_release_on',
        'basic_earned', 'thirteenth_month', 'thirteenth_month_already_paid',
        'cash_advance_balance', 'commission_advance_balance',
        'other_deduction', 'other_deduction_label', 'net_amount',
        'status', 'cleared_at', 'cleared_by_user_id', 'released_on', 'emailed_at', 'note',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'separation_date' => 'date',
            'unpaid_from' => 'date',
            'unpaid_days' => 'decimal:2',
            'unpaid_salary' => 'decimal:2',
            'unpaid_night_differential' => 'decimal:2',
            'unpaid_overtime' => 'decimal:2',
            'expected_release_on' => 'date',
            'basic_earned' => 'decimal:2',
            'thirteenth_month' => 'decimal:2',
            'thirteenth_month_already_paid' => 'decimal:2',
            'cash_advance_balance' => 'decimal:2',
            'commission_advance_balance' => 'decimal:2',
            'other_deduction' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'cleared_at' => 'datetime',
            'released_on' => 'date',
            'emailed_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function clearedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cleared_by_user_id');
    }

    /**
     * Why there is nothing against the thirteenth month, when there is not.
     *
     * A zero on its own reads as an oversight. Saying they served two months
     * against a four-month rule answers the question before it is asked, and
     * answers it the same way in six months when nobody remembers the policy
     * changing.
     */
    public function thirteenthMonthShortfallReason(): ?string
    {
        /*
         * Checked before short service, and whether or not anything is left.
         *
         * Somebody who left after the December run was paid has had that
         * taken off here, so the figure beside this is a balance rather than
         * a whole year — and if the December run covered them in full, it is
         * nothing at all. Falling through to the service minimum below would
         * tell them they were too new to earn a thirteenth month, when they
         * have already been paid one.
         */
        if ((float) $this->thirteenth_month_already_paid > 0) {
            return '₱' . number_format((float) $this->thirteenth_month_already_paid, 2)
                . ' was already paid in the ' . $this->for_year . ' 13th month run.';
        }

        $minimum = (float) PayrollSetting::number('final_pay_thirteenth_month_min_months', 0);

        if ((float) $this->thirteenth_month > 0 || $this->months_served === null || $minimum <= 0) {
            return null;
        }

        return 'Served ' . $this->months_served . ' month(s), under the '
            . rtrim(rtrim(number_format($minimum, 1), '0'), '.') . '-month minimum for a 13th month.';
    }

    /** The days they worked in the cutoff they left in. */
    public function unpaidTotal(): float
    {
        return round(
            (float) $this->unpaid_salary
            + (float) $this->unpaid_night_differential
            + (float) $this->unpaid_overtime,
            2,
        );
    }

    public function totalDeductions(): float
    {
        return round(
            (float) $this->cash_advance_balance
            + (float) $this->commission_advance_balance
            + (float) $this->other_deduction,
            2,
        );
    }

    public function isPayable(): bool
    {
        return $this->status === self::CLEARED;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::CLEARED => 'Cleared — ready to pay',
            self::RELEASED => 'Paid',
            self::CANCELLED => 'Cancelled',
            default => 'Held for clearance',
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            self::CLEARED => 'brand',
            self::RELEASED => 'green',
            self::CANCELLED => 'neutral',
            default => 'amber',
        };
    }
}
