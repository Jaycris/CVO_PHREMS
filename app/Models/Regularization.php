<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A recommendation that somebody be made Regular, and what management said.
 *
 * Nothing here changes an employee by itself. RegularizationService decides,
 * and the employee record follows — which is the whole point: the status used
 * to be the only record of the decision, and a dropdown is not a record.
 */
class Regularization extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    /** What somebody can be before they are made Regular. */
    public const REGULAR = 'Regular';

    protected $fillable = [
        'employee_id', 'status', 'previous_status', 'effective_date',
        'recommended_by_user_id', 'recommended_at', 'recommendation_note',
        'decided_by_user_id', 'decided_at', 'decision_note',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'recommended_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function recommendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recommended_by_user_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::PENDING);
    }

    public function scopeDecided(Builder $query): Builder
    {
        return $query->whereIn('status', [self::APPROVED, self::DECLINED]);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /**
     * Raised by the reset rather than by a person.
     *
     * Everybody who was already Regular when this was built was put back to
     * Probationary and queued here, so management could confirm the ones that
     * were genuine. Those rows have no recommender, and the queue says so —
     * otherwise they read as though HR had just proposed them.
     */
    public function isFromTheReset(): bool
    {
        return $this->recommended_by_user_id === null
            && $this->previous_status === self::REGULAR;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::PENDING => 'Waiting for approval',
            self::APPROVED => 'Approved',
            self::DECLINED => 'Declined',
            self::WITHDRAWN => 'Withdrawn',
            default => ucfirst($this->status),
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            self::PENDING => 'amber',
            self::APPROVED => 'green',
            self::DECLINED => 'red',
            default => 'neutral',
        };
    }
}
