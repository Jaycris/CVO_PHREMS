<?php

// EMP=EMP-1234 php artisan tinker dev/13th-missing.php
//
// Why somebody is not on the thirteenth month register. Walks the same gates
// ThirteenthMonthService::preview() walks, in order, and says which one shut.
// Then checks the one case the gates get wrong: a leaver who came back, whose
// settlement covers the stretch before they left and nothing after it.

$year = (int) (getenv('YEAR') ?: 2026);
$employee = \App\Models\Employee::with('employmentPeriods')
    ->where('employee_id', getenv('EMP'))->first();

if (! $employee) {
    print("Set EMP to a valid employee ID.\n");

    return;
}

$name = $employee->fullName() ?: $employee->employee_id;
$money = fn ($n) => '₱' . number_format((float) $n, 2);

print("\n{$name} ({$employee->employee_id}) — thirteenth month {$year}\n\n");

// --- the gates, in the order preview() applies them ----------------------

print('  include_in_payroll   : ' . ($employee->include_in_payroll ? 'yes' : 'NO — excluded here') . "\n");
print('  hire_date            : ' . ($employee->hire_date?->format('M j, Y') ?: '—') . "\n");
print('  separation_date      : ' . ($employee->separation_date?->format('M j, Y') ?: 'none') . "\n");

$finals = \App\Models\FinalPay::where('employee_id', $employee->id)
    ->where('for_year', $year)->get();

foreach ($finals as $f) {
    print("\n  Final pay #{$f->id} — {$f->status}"
        . ($f->status === \App\Models\FinalPay::CANCELLED ? ' (cancelled, does not exclude)' : '') . "\n");
    print('    separation       : ' . $f->separation_date->format('M j, Y') . "\n");
    print('    basic earned     : ' . $money($f->basic_earned) . "\n");
    print('    13th month       : ' . $money($f->thirteenth_month) . "\n");
    print('    already paid off : ' . $money($f->thirteenth_month_already_paid) . "\n");
    print('    months served    : ' . ($f->months_served ?? 'unknown') . "\n");
    print('    net              : ' . $money($f->net_amount)
        . ($f->released_on ? ' — paid ' . $f->released_on->format('M j, Y') : ' — NOT YET PAID') . "\n");
}

if ($finals->isEmpty()) {
    print("\n  Final pay            : none for {$year}\n");
}

// --- the register itself -------------------------------------------------

$run = \App\Models\PayrollRun::where('run_type', 'thirteenth_month')
    ->whereDate('period_start', "{$year}-01-01")->first();

$slip = $run
    ? \App\Models\Payslip::where('payroll_run_id', $run->id)
        ->where('employee_id', $employee->id)->first()
    : null;

print("\n  On the {$year} register : " . ($slip ? $money($slip->thirteenth_month_pay) : 'no') . "\n");

// --- what the gates cannot see ------------------------------------------

print("\n  Regular payslips this year\n");

$slips = \App\Models\Payslip::where('employee_id', $employee->id)
    ->whereHas('payrollRun', fn ($q) => $q->where('run_type', 'regular')
        ->whereIn('status', ['finalized', 'paid'])
        ->whereYear('pay_date', $year))
    ->with('payrollRun')->get()
    ->sortBy(fn ($p) => $p->payrollRun->pay_date->toDateString());

if ($slips->isEmpty()) {
    print("    none\n");
}

$after = 0.0;

foreach ($slips as $p) {
    $isAfter = $employee->separation_date
        && $p->payrollRun->pay_date->gt($employee->separation_date);
    $after += $isAfter ? (float) $p->basic_earned : 0.0;

    print('    ' . str_pad($p->payrollRun->pay_date->format('M j'), 8)
        . str_pad(number_format((float) $p->basic_earned, 2), 12, ' ', STR_PAD_LEFT)
        . ($isAfter ? '   <- after the separation date' : '') . "\n");
}

/*
 * A rehire is the gap. The settlement was worked out to the separation date,
 * so anything earned after it is in no thirteenth month anywhere: the register
 * skipped them for having left, and the final pay had not happened yet.
 */
if ($after > 0.01) {
    print("\n  EARNED AFTER LEAVING : " . $money($after) . ' — a thirteenth month of '
        . $money($after / 12) . "\n");
    print("  is in neither the settlement nor the register. They were rehired.\n");
}

print("\n");
