<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class CashAdvance extends Model
{
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'reference_no',
        'principal_amount',
        'amount_per_cutoff',
        'start_date',
        'status',
        'source',
        'deduction_plan',
        'repay_from',
        'approved_by_user_id',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'principal_amount' => 'decimal:2',
            'amount_per_cutoff' => 'decimal:2',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CashAdvancePayment::class);
    }

    public function totalPaid(): float
    {
        return (float) $this->payments()->sum('amount');
    }

    /**
     * Always derived, never stored — see the migration note. A cached column
     * would go stale the moment a payroll run is recomputed.
     */
    public function remainingBalance(): float
    {
        return round((float) $this->principal_amount - $this->totalPaid(), 2);
    }

    public function isSettled(): bool
    {
        return $this->remainingBalance() <= 0.0;
    }

    public function statusLabel(): string
    {
        return str($this->status)->replace('_', ' ')->title()->toString();
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            'paid' => 'green',
            'on_hold' => 'amber',
            'cancelled' => 'red',
            default => 'blue',
        };
    }

    /**
     * What to deduct on one payslip: the agreed instalment, but never more than
     * the outstanding balance, and never more than the payslip can bear.
     */
    public const FROM_PAYROLL = 'payroll';

    public const FROM_COMMISSION = 'commission';

    public function isRepaidFromCommission(): bool
    {
        return $this->repay_from === self::FROM_COMMISSION;
    }

    public function repaymentSourceLabel(): string
    {
        return $this->isRepaidFromCommission() ? 'Commission' : 'Payroll';
    }

    public function instalmentFor(float $netCeiling): float
    {
        return round(max(0, min(
            (float) $this->amount_per_cutoff,
            $this->remainingBalance(),
            $netCeiling
        )), 2);
    }

    /**
     * What a payslip should take, for an advance repaid from commission.
     *
     * Commission is meant to carry it, so salary only makes up the difference
     * — the agreed rule being that a lean commission run must not leave the
     * advance stalled, and a good one must not then be charged twice.
     *
     * The instalment is the agreed per-cutoff figure less whatever commission
     * already took in this same period. Nothing was collected there, and the
     * full instalment comes out of salary; the run covered it, and nothing
     * does. Which is what an agent asking for this would expect: the
     * deduction appears on their payslip only when their commission did not
     * pay it.
     */
    public function instalmentAfterCommission(
        float $netCeiling,
        Carbon|string $periodStart,
        Carbon|string $periodEnd,
    ): float {
        $alreadyTaken = (float) $this->payments()
            ->whereNotNull('commission_slip_id')
            ->whereDate('paid_on', '>=', Carbon::parse($periodStart)->toDateString())
            ->whereDate('paid_on', '<=', Carbon::parse($periodEnd)->toDateString())
            ->sum('amount');

        $due = (float) $this->amount_per_cutoff - $alreadyTaken;

        return round(max(0, min($due, $this->remainingBalance(), $netCeiling)), 2);
    }

    /**
     * What a commission slip should take.
     *
     * The whole outstanding balance rather than one cutoff's worth: commission
     * comes once a month against a schedule written in fortnights, and an
     * agent who asked for this wants it off their back, not halved.
     */
    public function commissionInstalmentFor(float $netCeiling): float
    {
        return round(max(0, min($this->remainingBalance(), $netCeiling)), 2);
    }

    /** Advances that should be deducted from a period ending on the given date. */
    public function scopeActiveOn(Builder $query, Carbon|string $periodEnd): Builder
    {
        return $query->where('status', 'active')
            ->whereDate('start_date', '<=', Carbon::parse($periodEnd)->toDateString());
    }
}
