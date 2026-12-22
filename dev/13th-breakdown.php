<?php

// EMP=EMP-1234 php artisan tinker 13th-breakdown.php
// Reads the finalized run, so it shows what was paid, not a fresh guess.

$year = (int) (getenv('YEAR') ?: 2026);
$employee = \App\Models\Employee::where('employee_id', getenv('EMP'))->first();
$run = \App\Models\PayrollRun::where('run_type', 'thirteenth_month')
    ->whereDate('period_start', "{$year}-01-01")->first();

if (! $employee || ! $run) {
    print("Set EMP to a valid employee ID, and check the {$year} run exists.\n");

    return;
}

$slip = \App\Models\Payslip::where('payroll_run_id', $run->id)
    ->where('employee_id', $employee->id)->first();

if (! $slip) {
    print(($employee->fullName() ?: $employee->employee_id) . " is not in the {$year} run.\n");

    return;
}

$cutoff = $slip->employee_snapshot['counted_pay_dates_up_to'] ?? "{$year}-12-31";

print("\n" . ($employee->fullName() ?: $employee->employee_id) . " — 13th month pay {$year}\n");
print('Counting payroll paid up to ' . \Illuminate\Support\Carbon::parse($cutoff)->format('M j, Y') . "\n\n");
print("  PAID     CUTOFF WORKED       BASIC EARNED\n");

$rows = \App\Models\Payslip::where('employee_id', $employee->id)
    ->whereHas('payrollRun', fn ($q) => $q->where('run_type', 'regular')
        ->whereIn('status', ['finalized', 'paid'])
        ->whereYear('pay_date', $year)
        ->whereDate('pay_date', '<=', $cutoff))
    ->with('payrollRun')->get()
    ->sortBy(fn ($p) => $p->payrollRun->pay_date->toDateString());

foreach ($rows as $p) {
    print('  ' . str_pad($p->payrollRun->pay_date->format('M j'), 9)
        . str_pad($p->payrollRun->period_start->format('M j') . '-' . $p->payrollRun->period_end->format('M j'), 19)
        . str_pad(number_format((float) $p->basic_earned, 2), 12, ' ', STR_PAD_LEFT) . "\n");
}

$system = (float) $rows->sum('basic_earned');
$opening = (float) \App\Models\ThirteenthMonthOpeningBalance::where('employee_id', $employee->id)
    ->where('for_year', $year)->value('basic_earned');
$total = $system + $opening;

$line = fn ($label, $value) => print('  ' . str_pad($label, 28) . str_pad(number_format($value, 2), 12, ' ', STR_PAD_LEFT) . "\n");

print("\n");
$line('From payslips here', $system);

if ($opening > 0.0) {
    $line('Entered by HR for earlier', $opening);
}

$line('Total basic pay earned', $total);
$line('Divided by 12', $total / 12);
print("\n");
$line('13TH MONTH PAY', (float) $slip->thirteenth_month_pay);

// A gap means a payroll was finalized after the run was built. The payslip is
// what was paid; the rest is the December portion still owed.
if (abs(round($total / 12, 2) - (float) $slip->thirteenth_month_pay) >= 0.01) {
    print("\n  Figures above now come to " . number_format($total / 12, 2)
        . ". A payroll was finalized\n  after this run was computed; the payslip is what was paid.\n");
}

print("\n  Basic pay only — no overtime, night differential, allowance or leave\n");
print("  conversion. Absences and unpaid leave already reduced each payslip's\n");
print("  basic earned, so they reduce this too.\n\n");
