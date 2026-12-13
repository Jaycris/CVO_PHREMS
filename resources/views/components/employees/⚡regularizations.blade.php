<?php

use App\Livewire\Concerns\WithTablePagination;
use App\Models\Employee;
use App\Models\Regularization;
use App\Services\RegularizationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Who becomes Regular, and who said so.
 *
 * Two jobs on one screen because they are two halves of one conversation: HR
 * puts somebody forward and management decides. Each half is gated on its own
 * permission, so an HR account sees the queue it filled but no buttons on it.
 *
 * Regular is not cosmetic — it decides whether leave is paid, and on 1 January
 * who receives a year of credits. That is why it stopped being a dropdown.
 */
new #[Layout('layouts.app')] class extends Component
{
    use WithTablePagination;

    public ?string $statusMessage = null;

    public string $search = '';

    #[Locked]
    public ?int $decidingId = null;

    public string $decisionNote = '';

    public string $decisionEffectiveDate = '';

    public bool $showDecision = false;

    #[Locked]
    public ?int $recommendingId = null;

    public string $recommendNote = '';

    public string $recommendEffectiveDate = '';

    public bool $showRecommend = false;

    public function canDecide(): bool
    {
        return Auth::user()?->can('employees.regularize') ?? false;
    }

    public function canRecommend(): bool
    {
        return Auth::user()?->can('employees.manage') ?? false;
    }

    public function updatedSearch(): void
    {
        $this->resetPage('eligible');
    }

    /* ---------------------------------------------------------------- HR */

    public function startRecommend(int $employeeId): void
    {
        abort_unless($this->canRecommend(), 403);

        $employee = Employee::findOrFail($employeeId);

        $this->recommendingId = $employee->id;
        $this->recommendNote = '';
        // Offered, not imposed: six months from hire is the usual answer and
        // the one nobody wants to work out by hand, but probation gets
        // extended and the field stays editable.
        $this->recommendEffectiveDate = $employee->hire_date
            ? $employee->hire_date->copy()->addMonthsNoOverflow(6)->toDateString()
            : Carbon::today()->toDateString();
        $this->resetValidation();
        $this->showRecommend = true;
    }

    public function closeRecommend(): void
    {
        $this->reset(['recommendingId', 'recommendNote', 'recommendEffectiveDate']);
        $this->resetValidation();
        $this->showRecommend = false;
    }

    public function recommend(RegularizationService $service): void
    {
        abort_unless($this->canRecommend(), 403);

        $this->validate([
            'recommendEffectiveDate' => ['required', 'date'],
            'recommendNote' => ['nullable', 'string', 'max:500'],
        ], [], ['recommendEffectiveDate' => 'effective date']);

        $employee = Employee::findOrFail($this->recommendingId);

        $service->recommend(
            $employee,
            Auth::user(),
            $this->recommendEffectiveDate,
            $this->recommendNote ?: null,
        );

        $this->statusMessage = ($employee->fullName() ?: $employee->employee_id)
            . ' has been put forward. Management has been told, and nothing changes until they approve it.';

        $this->closeRecommend();
    }

    /* -------------------------------------------------------- Management */

    public function review(int $id): void
    {
        abort_unless($this->canDecide(), 403);

        $regularization = Regularization::pending()->findOrFail($id);

        $this->decidingId = $regularization->id;
        $this->decisionNote = '';
        $this->decisionEffectiveDate = $regularization->effective_date?->toDateString()
            ?? Carbon::today()->toDateString();
        $this->resetValidation();
        $this->showDecision = true;
    }

    public function closeDecision(): void
    {
        $this->reset(['decidingId', 'decisionNote', 'decisionEffectiveDate']);
        $this->resetValidation();
        $this->showDecision = false;
    }

    public function decide(bool $approved, RegularizationService $service): void
    {
        abort_unless($this->canDecide(), 403);

        $rules = ['decisionEffectiveDate' => ['required', 'date']];

        if (! $approved) {
            $rules = ['decisionNote' => ['required', 'string', 'max:500']];
        }

        $this->validate($rules, [
            'decisionNote.required' => 'Say why, so HR and the employee know where this stands.',
        ], ['decisionEffectiveDate' => 'effective date']);

        $regularization = $service->decide(
            Regularization::with('employee')->findOrFail($this->decidingId),
            Auth::user(),
            $approved,
            $this->decisionNote ?: null,
            $approved ? $this->decisionEffectiveDate : null,
        );

        $employee = $regularization->employee;
        $name = $employee->fullName() ?: $employee->employee_id;

        if (! $approved) {
            $this->statusMessage = "Declined. {$name} stays {$employee->employment_status}.";
        } elseif ($regularization->effective_date?->isFuture()) {
            $this->statusMessage = "Approved. {$name} becomes Regular on "
                . $regularization->effective_date->format('F j, Y') . '.';
        } else {
            $this->statusMessage = "Approved. {$name} is now Regular.";
        }

        $this->closeDecision();
    }

    public function withdraw(int $id, RegularizationService $service): void
    {
        abort_unless($this->canRecommend(), 403);

        $service->withdraw(Regularization::findOrFail($id));

        $this->statusMessage = 'Withdrawn. Nothing was changed.';
    }

    public function with(): array
    {
        return [
            'queue' => Regularization::with(['employee', 'recommendedBy'])
                ->pending()
                ->oldest()
                ->paginate($this->perPage(), pageName: 'queue'),

            /*
             * Anybody not Regular and still here. Sorted by hire date so the
             * longest-serving — the ones most overdue — come first, which is
             * the order this list is actually read in.
             */
            'eligible' => Employee::query()
                ->with('employmentPeriods')
                ->whereNull('separation_date')
                ->where('employment_status', '!=', Regularization::REGULAR)
                ->whereDoesntHave('regularizations', fn ($query) => $query->where('status', Regularization::PENDING))
                ->when($this->search !== '', fn ($query) => $query->where(fn ($q) => $q
                    ->where('first_name', 'like', "%{$this->search}%")
                    ->orWhere('last_name', 'like', "%{$this->search}%")
                    ->orWhere('employee_id', 'like', "%{$this->search}%")))
                ->orderBy('hire_date')
                ->paginate($this->perPage(), pageName: 'eligible'),

            'history' => Regularization::with(['employee', 'decidedBy'])
                ->whereIn('status', [Regularization::APPROVED, Regularization::DECLINED, Regularization::WITHDRAWN])
                ->latest('decided_at')
                ->latest('id')
                ->paginate($this->perPage(), pageName: 'history'),

            'deciding' => $this->decidingId
                ? Regularization::with(['employee.employmentPeriods', 'recommendedBy'])->find($this->decidingId)
                : null,

            'recommending' => $this->recommendingId
                ? Employee::find($this->recommendingId)
                : null,
        ];
    }
};
?>

<div class="space-y-6">
    <div>
        <h1 class="text-xl font-bold text-[#0f172a] dark:text-white">Regularizations</h1>
        <p class="text-sm font-medium text-[#778599] dark:text-neutral-400">
            Nobody becomes Regular without management approving it. Regular status decides whether leave is paid,
            and on 1 January it decides who receives a year of leave credits.
        </p>
    </div>

    @if ($statusMessage)
        <div class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">{{ $statusMessage }}</div>
    @endif

    @if ($queue->total() > 0)
        <x-card :padding="false">
            <div class="border-b border-neutral-200 px-5 py-4 dark:border-neutral-800">
                <h2 class="text-[15px] font-bold text-[#0f172a] dark:text-white">
                    Waiting for Approval
                    <span class="ml-1 text-xs font-medium text-[#778599]">{{ $queue->total() }}</span>
                </h2>
                <p class="mt-0.5 text-xs font-medium text-[#778599]">
                    @if ($this->canDecide())
                        Approving makes them Regular on the effective date, not before.
                    @else
                        Management decides these. You will be told the outcome.
                    @endif
                </p>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-800">
                    <thead class="bg-[#f8fafc] dark:bg-neutral-800/50">
                        <tr>
                            <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Employee</th>
                            <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Hired</th>
                            <th class="px-4 py-4 text-right text-xs font-medium uppercase tracking-wide text-[#778599]">Served</th>
                            <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Effective</th>
                            <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Put forward by</th>
                            <th class="px-4 py-4"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-neutral-800">
                        @foreach ($queue as $item)
                            <tr wire:key="queue-{{ $item->id }}">
                                <td class="px-4 py-3">
                                    <p class="font-medium text-[#65758c] dark:text-white">{{ $item->employee->fullName() ?: $item->employee->employee_id }}</p>
                                    <p class="text-xs font-medium text-[#778599]">{{ $item->employee->employee_id }} · now {{ $item->employee->employment_status }}</p>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 font-medium text-[#778599]">
                                    {{ $item->employee->hire_date?->format('M j, Y') ?? '—' }}
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-right font-medium tabular-nums text-[#778599]">
                                    {{ $item->employee->monthsOfService() }} mo
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 font-medium text-[#778599]">
                                    {{ $item->effective_date?->format('M j, Y') ?? '—' }}
                                </td>
                                <td class="px-4 py-3 font-medium text-[#778599]">
                                    @if ($item->isFromTheReset())
                                        <span class="text-amber-700 dark:text-amber-300">Was already Regular</span>
                                    @else
                                        {{ $item->recommendedBy?->name ?? '—' }}
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right">
                                    @if ($this->canDecide())
                                        <button wire:click="review({{ $item->id }})"
                                                @click="$wire.showDecision = true"
                                                class="mr-3 font-medium text-brand-700 hover:text-brand-800 dark:text-brand-400">Review</button>
                                    @endif
                                    @if ($this->canRecommend())
                                        <button wire:click="withdraw({{ $item->id }})"
                                                wire:confirm="Withdraw this recommendation? Nothing will change."
                                                class="font-medium text-[#778599] hover:text-[#0f172a] dark:hover:text-white">Withdraw</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="border-t border-neutral-200 px-4 py-3 dark:border-neutral-800">
                {{ $queue->links() }}
            </div>
        </x-card>
    @endif

    @if ($this->canRecommend())
        <x-card :padding="false">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 px-5 py-4 dark:border-neutral-800">
                <div>
                    <h2 class="text-[15px] font-bold text-[#0f172a] dark:text-white">Not Yet Regular</h2>
                    <p class="mt-0.5 text-xs font-medium text-[#778599]">Longest-serving first, so nobody is overlooked.</p>
                </div>
                <input type="text" wire:model.live.debounce.300ms="search" placeholder="Search employees..."
                       class="h-10 w-64 rounded-xl border border-ink-200 bg-white px-4 text-sm font-medium text-ink-700 shadow-sm placeholder:text-ink-500 focus:border-brand-500 focus:ring-brand-500 dark:border-white/10 dark:bg-ink-900 dark:text-white">
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-800">
                    <thead class="bg-[#f8fafc] dark:bg-neutral-800/50">
                        <tr>
                            <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Employee</th>
                            <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Status</th>
                            <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Hired</th>
                            <th class="px-4 py-4 text-right text-xs font-medium uppercase tracking-wide text-[#778599]">Served</th>
                            <th class="px-4 py-4"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-100 dark:divide-neutral-800">
                        @forelse ($eligible as $employee)
                            @php($months = $employee->monthsOfService())
                            <tr wire:key="eligible-{{ $employee->id }}">
                                <td class="px-4 py-3">
                                    <p class="font-medium text-[#65758c] dark:text-white">{{ $employee->fullName() ?: $employee->employee_id }}</p>
                                    <p class="text-xs font-medium text-[#778599]">{{ $employee->employee_id }}</p>
                                </td>
                                <td class="px-4 py-3">
                                    <x-badge color="amber">{{ $employee->employment_status }}</x-badge>
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 font-medium text-[#778599]">
                                    {{ $employee->hire_date?->format('M j, Y') ?? '—' }}
                                </td>
                                <td class="whitespace-nowrap px-4 py-3 text-right font-medium tabular-nums {{ $months >= 6 ? 'font-bold text-[#0f172a] dark:text-white' : 'text-[#778599]' }}">
                                    {{ $months }} mo
                                </td>
                                <td class="px-4 py-3 text-right">
                                    <button wire:click="startRecommend({{ $employee->id }})"
                                            @click="$wire.showRecommend = true"
                                            class="font-medium text-brand-700 hover:text-brand-800 dark:text-brand-400">Recommend</button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-sm font-medium text-[#778599]">
                                    Everybody still here is already Regular.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="border-t border-neutral-200 px-4 py-3 dark:border-neutral-800">
                {{ $eligible->links() }}
            </div>
        </x-card>
    @endif

    <x-card :padding="false">
        <div class="border-b border-neutral-200 px-5 py-4 dark:border-neutral-800">
            <h2 class="text-[15px] font-bold text-[#0f172a] dark:text-white">Decided</h2>
            <p class="mt-0.5 text-xs font-medium text-[#778599]">
                Declines are kept. "We looked at this in October and said not yet" is the answer when it is asked again.
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-800">
                <thead class="bg-[#f8fafc] dark:bg-neutral-800/50">
                    <tr>
                        <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Employee</th>
                        <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Outcome</th>
                        <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Effective</th>
                        <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Decided by</th>
                        <th class="px-4 py-4 text-left text-xs font-medium uppercase tracking-wide text-[#778599]">Note</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-neutral-800">
                    @forelse ($history as $item)
                        <tr wire:key="history-{{ $item->id }}">
                            <td class="px-4 py-3">
                                <p class="font-medium text-[#65758c] dark:text-white">{{ $item->employee?->fullName() ?: $item->employee?->employee_id }}</p>
                                <p class="text-xs font-medium text-[#778599]">{{ $item->employee?->employee_id }}</p>
                            </td>
                            <td class="px-4 py-3">
                                <x-badge :color="$item->statusColor()">{{ $item->statusLabel() }}</x-badge>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 font-medium text-[#778599]">
                                {{ $item->effective_date?->format('M j, Y') ?? '—' }}
                            </td>
                            <td class="px-4 py-3 font-medium text-[#778599]">
                                {{ $item->decidedBy?->name ?? '—' }}
                                @if ($item->decided_at)
                                    <span class="block text-xs">{{ $item->decided_at->format('M j, Y') }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-medium text-[#778599]">{{ $item->decision_note ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-10 text-center text-sm font-medium text-[#778599]">
                                Nothing decided yet.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="border-t border-neutral-200 px-4 py-3 dark:border-neutral-800">
            {{ $history->links() }}
        </div>
    </x-card>

    {{-- Recommend --}}
    <x-modal wire="showRecommend" onClose="closeRecommend" maxWidth="lg">
        @if ($recommending)
            <div class="space-y-4">
                <h2 class="text-lg font-bold text-[#0f172a] dark:text-white">Recommend for regularization</h2>
                <p class="text-sm font-medium text-[#778599]">
                    Putting <strong class="text-[#0f172a] dark:text-white">{{ $recommending->fullName() ?: $recommending->employee_id }}</strong>
                    forward. They stay {{ $recommending->employment_status }} until management approves it.
                </p>

                <div>
                    <x-label>Regular from</x-label>
                    <x-date-picker model="recommendEffectiveDate" />
                    <p class="mt-1 text-xs font-medium text-[#778599]">
                        Six months after their hire date is filled in for you. Change it if probation was extended.
                    </p>
                    @error('recommendEffectiveDate') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <x-label>Note for management <span class="font-medium text-[#778599]">(optional)</span></x-label>
                    <x-textarea wire:model="recommendNote" rows="3" placeholder="Anything they should know before deciding." />
                    @error('recommendNote') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-button type="button" variant="secondary" wire:click="closeRecommend">Cancel</x-button>
                    <x-button type="button" wire:click="recommend">Put forward</x-button>
                </div>
            </div>
        @endif
    </x-modal>

    {{-- Decide --}}
    <x-modal wire="showDecision" onClose="closeDecision" maxWidth="lg">
        @if ($deciding)
            <div class="space-y-4">
                <h2 class="text-lg font-bold text-[#0f172a] dark:text-white">Regularization</h2>
                <div>
                    <p class="text-base font-bold text-[#0f172a] dark:text-white">
                        {{ $deciding->employee->fullName() ?: $deciding->employee->employee_id }}
                    </p>
                    <p class="text-xs font-medium text-[#778599]">
                        {{ $deciding->employee->employee_id }} ·
                        hired {{ $deciding->employee->hire_date?->format('F j, Y') ?? 'unknown' }} ·
                        currently {{ $deciding->employee->employment_status }}
                    </p>
                </div>

                @if ($deciding->isFromTheReset())
                    <div class="rounded-lg bg-amber-50 p-3 text-sm font-medium text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">
                        This person was already marked Regular before approvals were required, and was put back pending
                        your confirmation. Approving restores them.
                    </div>
                @endif

                @if ($deciding->recommendation_note)
                    <p class="text-sm font-medium text-[#778599]">
                        <strong class="text-[#0f172a] dark:text-white">Recommendation:</strong> {{ $deciding->recommendation_note }}
                    </p>
                @endif

                <div>
                    <x-label>Regular from</x-label>
                    <x-date-picker model="decisionEffectiveDate" />
                    <p class="mt-1 text-xs font-medium text-[#778599]">
                        A date in the future is recorded now and takes effect on the day — they stay
                        {{ $deciding->employee->employment_status }} until then.
                    </p>
                    @error('decisionEffectiveDate') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div>
                    <x-label>Note <span class="font-medium text-[#778599]">(required to decline)</span></x-label>
                    <x-textarea wire:model="decisionNote" rows="3" placeholder="Goes to HR and to the employee." />
                    @error('decisionNote') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <x-button type="button" variant="secondary" wire:click="closeDecision">Cancel</x-button>
                    <x-button type="button" variant="danger" wire:click="decide(false)">Decline</x-button>
                    <x-button type="button" wire:click="decide(true)">Approve</x-button>
                </div>
            </div>
        @endif
    </x-modal>
</div>
