<?php

use App\Models\CommissionScheme;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public string $employee_id = '';
    public string $first_name = '';
    public string $middle_name = '';
    public string $last_name = '';
    public string $gender = '';
    public string $phone_name = '';
    public string $workplace_type = '';
    // A string, not a bool: an option value is text, and a bool matches
    // neither "1" nor "0", so the browser shows the first option instead.
    public string $tracks_attendance = '1';
    public string $employment_type = '';
    public string $company_email = '';
    public string $personal_email = '';
    public ?int $position_id = null;
    public ?int $department_id = null;
    public string $hire_date = '';
    public string $basic_salary = '';
    public string $allowance = '0';
    public string $commission_scheme = '';
    public string $commission_frequency = 'none';
    public string $quota = '';
    public string $employment_status = 'Probationary';
    public ?int $reports_to_id = null;
    public bool $welcome_sms = false;

    public function mount(): void
    {
        $this->employee_id = Employee::generateEmployeeId();
    }

    /**
     * Whether this person earns commission.
     *
     * Per person, not per department. Somebody in Admin may well sell,
     * and somebody in Sales may not — this used to check that the
     * department was literally named "Sales", which hid the whole
     * section from the first and would have stripped every agent's setup
     * the day that department was renamed.
     */
    public function earnsCommission(): bool
    {
        return $this->commission_frequency !== 'none';
    }

    public function save(): void
    {
        $rules = [
            'employee_id' => ['required', 'string', 'max:50', 'unique:employees,employee_id'],
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            // Nullable here even though onboarding requires it: HR may not know
            // at the point of creating the record, and the employee fills it in.
            'gender' => ['nullable', 'in:Male,Female'],
            'phone_name' => ['nullable', 'string', 'max:255'],
            'tracks_attendance' => ['required', 'in:0,1'],
            'workplace_type' => ['nullable', 'in:Onsite,Hybrid,Remote'],
            'employment_type' => ['nullable', 'in:Full-time,Part-time'],
            'company_email' => ['required', 'email', 'unique:employees,company_email'],
            'personal_email' => ['required', 'email'],
            'position_id' => ['required', 'exists:positions,id'],
            'department_id' => ['required', 'exists:departments,id'],
            'hire_date' => ['required', 'date'],
            'basic_salary' => ['required', 'numeric', 'min:0'],
            'allowance' => ['nullable', 'numeric', 'min:0'],
            // Nobody is hired Regular. It is granted by management through
            // the approval queue, never typed in on day one.
            'employment_status' => ['required', 'in:Probationary,Contract,Training'],
            'reports_to_id' => ['nullable', 'exists:employees,id'],
            'welcome_sms' => ['boolean'],
            // How often their commission is worked out. Drives which
            // commission run pre-selects them.
            'commission_frequency' => ['required', 'in:none,monthly,biweekly'],
        ];

        if ($this->earnsCommission()) {
            $rules['commission_scheme'] = ['required', Rule::in(array_keys(CommissionScheme::options()))];
            $rules['quota'] = ['required', 'numeric', 'min:0'];
        }

        $data = $this->validate($rules);

        /*
         * An untouched dropdown submits an empty string, and gender is an ENUM
         * in MySQL — writing '' to it fails outright with "Data truncated"
         * rather than storing a blank. Empty means not set, so store null.
         */
        foreach (['gender', 'workplace_type', 'employment_type'] as $optional) {
            if (($data[$optional] ?? null) === '') {
                $data[$optional] = null;
            }
        }

        if (! $this->earnsCommission()) {
            $data['commission_scheme'] = null;
            $data['quota'] = null;
        }

        // Back to a bool for the column, now the <select> has had its string.
        $data['tracks_attendance'] = $data['tracks_attendance'] === '1';

        $employee = Employee::create($data);

        $this->redirect(route('employees.show', $employee), navigate: true);
    }

    public function with(): array
    {
        return [
            'departments' => Department::orderBy('name')->get(),
            'positions' => Position::orderBy('title')->get(),
            'potentialManagers' => Employee::supervisors()->with('position')->orderBy('employee_id')->get(),
        ];
    }
};
?>

<div class="space-y-7">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-3xl font-bold tracking-tight text-ink-950 dark:text-white">Add Employee</h1>
            <p class="mt-2 text-sm font-medium text-[#526783] dark:text-ink-400">Create the HR-managed profile before sending the onboarding invitation.</p>
        </div>

        <x-button as="a" variant="secondary" href="{{ route('employees.index') }}" wire:navigate class="h-10 px-4">
            Back to Employees
        </x-button>
    </div>

    <form wire:submit="save" class="grid gap-6 xl:grid-cols-[1fr_20rem]">
        <div class="space-y-6">
            <section class="professional-panel overflow-hidden rounded-2xl">
                <div class="border-b border-ink-200 bg-ink-50 px-6 py-5 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-bold uppercase tracking-[0.18em] text-brand-700 dark:text-brand-300">Employee Profile</p>
                    <h2 class="mt-1 text-xl font-bold text-ink-950 dark:text-white">Basic Information</h2>
                </div>

                <div class="grid grid-cols-1 gap-5 p-6 sm:grid-cols-3">
                    <div>
                        <x-label>Employee ID</x-label>
                        <x-input type="text" value="{{ $employee_id }}" disabled readonly class="cursor-not-allowed bg-ink-50 font-semibold opacity-100 dark:bg-white/5" />
                        <p class="mt-1 text-xs font-medium text-[#778599]">Assigned automatically.</p>
                        @error('employee_id') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>First Name</x-label>
                        <x-input wire:model="first_name" type="text" />
                        @error('first_name') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Middle Name <span class="font-medium text-[#778599]">(optional)</span></x-label>
                        <x-input wire:model="middle_name" type="text" />
                    </div>
                    <div>
                        <x-label>Last Name</x-label>
                        <x-input wire:model="last_name" type="text" />
                        @error('last_name') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Gender <span class="font-medium text-[#778599]">(optional)</span></x-label>
                        <x-select wire:model="gender">
                            <option value="">Not set</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                        </x-select>
                        @error('gender') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Phone Name <span class="font-medium text-[#778599]">(optional)</span></x-label>
                        <x-input wire:model="phone_name" type="text" />
                        <p class="mt-1 text-xs font-medium text-[#778599]">The name they use for CRM work, if it differs from their own. The CRM splits it into a first and last name. Leave blank and their real name is used.</p>
                    </div>
                    <div>
                        <x-label>Company Email</x-label>
                        <x-input wire:model="company_email" type="email" />
                        @error('company_email') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <x-label>Personal Email</x-label>
                        <x-input wire:model="personal_email" type="email" />
                        <p class="mt-1 text-xs font-medium text-[#778599]">The onboarding invitation can be sent here or to the company email.</p>
                        @error('personal_email') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                </div>
            </section>

            <section class="professional-panel relative z-10 overflow-visible rounded-2xl">
                <div class="rounded-t-2xl border-b border-ink-200 bg-ink-50 px-6 py-5 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-bold uppercase tracking-[0.18em] text-brand-700 dark:text-brand-300">Employment</p>
                    <h2 class="mt-1 text-xl font-bold text-ink-950 dark:text-white">Assignment And Compensation</h2>
                </div>

                <div class="grid grid-cols-1 gap-5 p-6 sm:grid-cols-3">
                    <div>
                        <x-label>Department</x-label>
                        <x-select wire:model.live="department_id">
                            <option value="">Select department</option>
                            @foreach ($departments as $department)
                                <option value="{{ $department->id }}">{{ $department->name }}</option>
                            @endforeach
                        </x-select>
                        @error('department_id') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Workplace Type <span class="font-medium text-[#778599]">(optional)</span></x-label>
                        <x-select wire:model="workplace_type">
                            <option value="">Not set</option>
                            <option value="Onsite">Onsite</option>
                            <option value="Hybrid">Hybrid</option>
                            <option value="Remote">Remote</option>
                        </x-select>
                        <p class="mt-1 text-xs font-medium text-[#778599]">Where they work. Sent to the CRM when creating their user.</p>
                        @error('workplace_type') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div class="min-w-0">
                        <x-label>Clocks in and out?</x-label>
                        <x-select wire:model="tracks_attendance">
                            <option value="1" @selected($tracks_attendance === '1')>Yes — uses the punch clock</option>
                            <option value="0" @selected($tracks_attendance === '0')>No — fixed work, no punching</option>
                        </x-select>
                        <p class="mt-1 text-xs font-medium text-[#778599]">Set per person, whatever their department. Choose No and payroll counts every scheduled day as worked, so no absence is ever deducted.</p>
                        @error('tracks_attendance') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Job Title / Position</x-label>
                        <x-select wire:model="position_id">
                            <option value="">Select position</option>
                            @foreach ($positions as $position)
                                <option value="{{ $position->id }}">{{ $position->title }}</option>
                            @endforeach
                        </x-select>
                        @error('position_id') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Hire Date</x-label>
                        <div class="relative" x-data="datePicker($wire.entangle('hire_date').live)" @click.outside="open = false">
                            <button type="button" @click="open = !open" class="flex h-11 w-full items-center justify-between rounded-lg border border-ink-200 bg-white px-3.5 text-left text-sm font-semibold text-ink-700 shadow-sm transition hover:border-brand-300 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20 dark:border-white/10 dark:bg-ink-900 dark:text-white">
                                <span x-text="display()"></span>
                                <x-icon name="calendar" class="h-4 w-4 text-ink-400" />
                            </button>
                            <div x-cloak x-show="open" x-transition class="absolute z-50 mt-2 w-80 rounded-2xl border border-ink-200 bg-white p-4 shadow-xl shadow-ink-200/70 dark:border-white/10 dark:bg-ink-900 dark:shadow-black/30">
                                <div class="mb-4 flex items-center justify-between">
                                    <button type="button" @click="previousMonth()" class="rounded-lg p-2 text-ink-500 hover:bg-ink-100 dark:hover:bg-white/10"><x-icon name="chevron-down" class="h-4 w-4 rotate-90" /></button>
                                    <div class="flex items-center gap-1.5">
                                        <label class="sr-only">Calendar month</label>
                                        <select x-model.number="month" aria-label="Calendar month" class="h-9 w-28 shrink-0 rounded-lg border border-ink-200 bg-white px-2 text-sm font-bold text-ink-950 focus:border-brand-500 focus:ring-brand-500 dark:border-white/10 dark:bg-ink-950 dark:text-white">
                                            <template x-for="(monthName, monthIndex) in monthNames" :key="monthName">
                                                <option :value="monthIndex" x-text="monthName"></option>
                                            </template>
                                        </select>

                                        <label class="sr-only">Calendar year</label>
                                        <select x-model.number="year" aria-label="Calendar year" class="h-9 w-24 shrink-0 rounded-lg border border-ink-200 bg-white px-2 text-sm font-bold text-ink-950 focus:border-brand-500 focus:ring-brand-500 dark:border-white/10 dark:bg-ink-950 dark:text-white" style="width: 6rem; min-width: 6rem;">
                                            @for ($calendarYear = now()->year + 20; $calendarYear >= now()->year - 100; $calendarYear--)
                                                <option value="{{ $calendarYear }}">{{ $calendarYear }}</option>
                                            @endfor
                                        </select>
                                    </div>
                                    <button type="button" @click="nextMonth()" class="rounded-lg p-2 text-ink-500 hover:bg-ink-100 dark:hover:bg-white/10"><x-icon name="chevron-down" class="h-4 w-4 -rotate-90" /></button>
                                </div>
                                <div class="grid grid-cols-7 gap-1 text-center text-xs font-bold uppercase text-ink-400">
                                    <template x-for="dayName in dayNames" :key="dayName"><div x-text="dayName"></div></template>
                                </div>
                                <div class="mt-2 grid grid-cols-7 gap-1 text-sm">
                                    <template x-for="blank in firstDay()" :key="`blank-${blank}`"><div></div></template>
                                    <template x-for="day in daysInMonth()" :key="day">
                                        <button type="button" @click="select(day)" class="rounded-lg px-2 py-2 font-semibold text-ink-700 hover:bg-brand-50 hover:text-brand-700 dark:text-ink-200 dark:hover:bg-brand-500/10" :class="{ 'bg-brand-700 text-white hover:bg-brand-700 hover:text-white dark:bg-brand-600': isSelected(day) }" x-text="day"></button>
                                    </template>
                                </div>
                            </div>
                        </div>
                        @error('hire_date') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Employment Status</x-label>
                        <x-select wire:model="employment_status">
                            <option value="Probationary">Probationary</option>
                            <option value="Contract">Contract</option>
                            <option value="Training">Training</option>
                        </x-select>
                        <p class="mt-1 text-xs font-medium text-[#778599]">Their standing in the company. Regular is granted later by management, through Regularizations.</p>
                        @error('employment_status') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Employment Type <span class="font-medium text-[#778599]">(optional)</span></x-label>
                        <x-select wire:model="employment_type">
                            <option value="">Not set</option>
                            <option value="Full-time">Full-time</option>
                            <option value="Part-time">Part-time</option>
                        </x-select>
                        <p class="mt-1 text-xs font-medium text-[#778599]">How many hours they are engaged for.</p>
                        @error('employment_type') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Basic Salary (monthly)</x-label>
                        <x-input wire:model="basic_salary" type="number" step="0.01" />
                        @error('basic_salary') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <x-label>Allowance</x-label>
                        <x-input wire:model="allowance" type="number" step="0.01" />
                    </div>
                    <div class="sm:col-span-2">
                        <x-label>Reports To</x-label>
                        <x-select wire:model="reports_to_id">
                            <option value="">None</option>
                            @foreach ($potentialManagers as $manager)
                                <option value="{{ $manager->id }}">{{ $manager->employee_id }} - {{ $manager->fullName() ?: $manager->company_email }} ({{ $manager->position?->title }})</option>
                            @endforeach
                        </x-select>
                        <p class="mt-1 text-xs font-medium text-[#778599]">
                            @if ($potentialManagers->isEmpty())
                                No supervisory positions exist yet. Mark a position as supervisory under Positions to populate this list.
                            @else
                                Only employees in supervisory positions are listed. Leave approvals route here.
                            @endif
                        </p>
                    </div>
                    <div class="sm:col-span-3">
                        <label class="flex items-start gap-3 rounded-lg border border-ink-200 bg-ink-50/60 p-4 dark:border-white/10 dark:bg-white/5">
                            <input type="checkbox" wire:model="welcome_sms" class="mt-0.5 h-4 w-4 rounded border-ink-300 text-brand-700 focus:ring-brand-500">
                            <span>
                                <span class="block text-sm font-semibold text-ink-900 dark:text-white">Send a welcome text</span>
                                <span class="mt-0.5 block text-xs font-medium text-[#778599]">Texted once to their mobile number when onboarding is complete, their password is set, their account is enabled and they are active. Uses 1 SMS credit.</span>
                            </span>
                        </label>
                    </div>
                </div>
            </section>

            <section class="professional-panel overflow-hidden rounded-2xl border-brand-200 bg-brand-50/60 dark:border-brand-500/20 dark:bg-brand-500/10">
                <div class="border-b border-brand-100 px-6 py-5 dark:border-brand-500/20">
                    <p class="text-xs font-bold uppercase tracking-[0.18em] text-brand-700 dark:text-brand-300">Sales Compensation</p>
                    <h2 class="mt-1 text-xl font-bold text-ink-950 dark:text-white">Commission Setup</h2>
                </div>
                <div class="grid grid-cols-1 gap-5 p-6 sm:grid-cols-2">
                    <div>
                        <x-label>Earns commission?</x-label>
                        <x-select wire:model.live="commission_frequency">
                            <option value="none">No</option>
                            <option value="monthly">Yes — monthly</option>
                            <option value="biweekly">Yes — bi-weekly</option>
                        </x-select>
                        <p class="mt-1 text-xs font-medium text-[#778599]">Set per person, whatever their department. Pre-selects them on commission runs of that kind; they can still be added to any run by hand.</p>
                        @error('commission_frequency') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    @if ($this->earnsCommission())
                        <div>
                            <x-label>Commission Scheme</x-label>
                            <x-select wire:model="commission_scheme">
                                <option value="">Select scheme</option>
                                @foreach (\App\Models\CommissionScheme::options() as $schemeName)
                                    <option value="{{ $schemeName }}">{{ $schemeName }}</option>
                                @endforeach
                            </x-select>
                            <p class="mt-1 text-xs font-medium text-[#778599]">Kept in step with the CRM whenever this profile is opened.</p>
                            @error('commission_scheme') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <x-label>Agent Target</x-label>
                            <x-input wire:model="quota" type="number" step="0.01" />
                            <p class="mt-1 text-xs font-medium text-[#778599]">In US dollars. Must match Agent Target in the CRM commission profile &mdash; the CRM measures every agent against its own figure, not this one.</p>
                            @error('quota') <p class="mt-1.5 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </div>
            </section>
        </div>

        <aside class="space-y-4">
            <div class="professional-panel rounded-2xl p-5">
                <p class="text-xs font-bold uppercase tracking-[0.18em] text-brand-700 dark:text-brand-300">Next Step</p>
                <h2 class="mt-2 text-lg font-bold text-ink-950 dark:text-white">Onboarding Invitation</h2>
                <p class="mt-2 text-sm font-medium leading-6 text-ink-600 dark:text-ink-300">After saving, you can choose whether to send the onboarding link to the employee's company or personal email.</p>
            </div>

            <div class="professional-panel rounded-2xl p-5">
                <p class="text-xs font-bold uppercase tracking-[0.18em] text-ink-500 dark:text-ink-400">Profile ID</p>
                <p class="mt-2 text-2xl font-bold text-ink-950 dark:text-white">{{ $employee_id }}</p>
                <p class="mt-1 text-xs font-semibold text-brand-700 dark:text-brand-300">Generated automatically</p>
            </div>

            <div class="professional-panel sticky top-24 rounded-2xl p-5">
                <div class="flex flex-col gap-3">
                    <x-button type="submit" class="w-full">Save Employee</x-button>
                    <x-button as="a" variant="secondary" href="{{ route('employees.index') }}" wire:navigate class="w-full">Cancel</x-button>
                </div>
            </div>
        </aside>
    </form>
</div>
