<?php

use App\Http\Controllers\CashLedgerExportController;
use App\Http\Controllers\CommissionSlipPdfController;
use App\Http\Controllers\EmployeeExportController;
use App\Http\Controllers\MaintenancePreviewController;
use App\Http\Controllers\AgentPaySlipPdfController;
use App\Http\Controllers\MyPayslipPdfController;
use App\Http\Controllers\PayrollRegisterExportController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login');

Route::middleware('guest')->group(function () {
    Route::livewire('/login', 'auth.login')->name('login');
});

Route::middleware('signed')->group(function () {
    Route::livewire('/onboarding/{employee}', 'public.onboarding-form')->name('onboarding.show');
    Route::livewire('/set-password/{user}', 'public.set-password')->name('password.setup');

    // Separate from the invitation above: that one activates a new account and
    // refuses anybody who already has a password. This is for somebody locked
    // out of an account they have been using.
    Route::livewire('/reset-password/{user}', 'public.reset-password')->name('password.reset');
});

Route::middleware(['auth', 'active'])->group(function () {
    /*
     * Self-service. Open to every signed-in user, whatever their access tier —
     * these pages only ever show the signer's own record.
     */
    Route::livewire('/dashboard', 'dashboard')->name('dashboard');
    Route::livewire('/attendance', 'attendance.punch-clock')->name('attendance.punch');
    Route::livewire('/my-profile', 'my-profile')->name('my-profile');

    // The noticeboard is for everybody to read. The page itself shows the
    // posting controls only to announcements.manage, so there is no permission
    // on the route — gating it would hide the notices from the people they
    // were written for.
    Route::livewire('/announcements', 'announcements.index')->name('announcements.index');

    // The page decides what belongs to the signer; there is no permission for
    // "your own payslip".
    Route::livewire('/my-payslips', 'my-payslips')->name('my-payslips');
    Route::livewire('/my-payslips/{payslip}', 'my-payslips')->name('my-payslips.show');
    Route::get('/my-payslips/{payslip}/download', MyPayslipPdfController::class)->name('my-payslips.download');

    // An agent's own pay slip for pay made outside payroll. The controller
    // checks it is theirs, same as the payslip download above.
    Route::get('/my-payslips/agent/{agentPayment}/download', [AgentPaySlipPdfController::class, 'download'])->name('my-payslips.agent-download');

    // Commission figures come from the CRM. The page shows the signer's own
    // slip, so it needs no permission — same reasoning as My Payslips.
    Route::livewire('/my-commission', 'my-commission')->name('my-commission');
    Route::livewire('/my-commission/{slip}', 'my-commission')->name('my-commission.show');
    Route::get('/my-commission/{slip}/download', CommissionSlipPdfController::class)->name('my-commission.download');

    /*
     * Filing and approving. Everyone may file; the pages themselves decide what
     * else is shown, since a supervisor's queue comes from who reports to them
     * rather than from a permission.
     */
    Route::livewire('/overtime', 'overtime.index')->name('overtime.index');
    Route::livewire('/overtime/create', 'overtime.create')->name('overtime.create');
    Route::livewire('/overtime/{overtimeRequest}', 'overtime.show')->name('overtime.show');

    Route::livewire('/cash-advance-requests', 'cash-advance-requests.index')->name('cash-advance-requests.index');
    Route::livewire('/my-reimbursements', 'my-reimbursements')->name('my-reimbursements');

    // Everyone may ask; the page decides whose queue to show, since an
    // approver is found from who reports to them rather than a permission.
    Route::livewire('/requests', 'requests.index')->name('requests.index');

    Route::livewire('/leave-requests', 'leave-requests.index')->name('leave-requests.index');
    Route::livewire('/leave-requests/create', 'leave-requests.create')->name('leave-requests.create');
    Route::livewire('/leave-requests/{leaveRequest}', 'leave-requests.show')->name('leave-requests.show');

    /*
     * Administration. Each page is gated on the permission it needs, resolved
     * from the user's position and any individual grants.
     */
    Route::middleware('can:org.departments.manage')->group(function () {
        Route::livewire('/org/departments', 'org.departments')->name('org.departments');
    });

    Route::middleware('can:org.positions.manage')->group(function () {
        Route::livewire('/org/positions', 'org.positions')->name('org.positions');
    });

    Route::middleware('can:recruitment.manage')->group(function () {
        Route::livewire('/recruitment', 'recruitment.index')->name('recruitment.index');
    });

    Route::middleware('can:users.manage')->group(function () {
        Route::livewire('/users', 'users.index')->name('users.index');
    });

    Route::middleware('can:employees.manage')->group(function () {
        Route::livewire('/employees', 'employees.index')->name('employees.index');
        Route::livewire('/employees/create', 'employees.create')->name('employees.create');
        Route::livewire('/employees/{employee}/edit', 'employees.edit')->name('employees.edit');
        Route::livewire('/employees/{employee}', 'employees.show')->name('employees.show');
    });

    Route::middleware('can:schedules.manage')->group(function () {
        Route::livewire('/schedules', 'schedules.index')->name('schedules.index');
    });

    Route::middleware('can:attendance.view_all')->group(function () {
        Route::livewire('/dtr', 'attendance.dtr')->name('attendance.dtr');
    });

    Route::middleware('can:attendance.offsite.manage')->group(function () {
        Route::livewire('/offsite-work', 'attendance.offsite-work')->name('attendance.offsite');
    });

    Route::middleware('can:attendance.networks.manage')->group(function () {
        Route::livewire('/office-networks', 'attendance.office-networks')->name('attendance.networks');
    });

    Route::middleware('can:holidays.manage')->group(function () {
        Route::livewire('/holidays', 'holidays.index')->name('holidays.index');
    });

    Route::middleware('can:requests.types.manage')->group(function () {
        Route::livewire('/request-types', 'request-types.index')->name('request-types.index');
    });

    Route::middleware('can:leave.types.manage')->group(function () {
        Route::livewire('/leave-types', 'leave-types.index')->name('leave-types.index');
    });

    Route::middleware('can:cash_advances.manage')->group(function () {
        Route::livewire('/cash-advances', 'cash-advances.index')->name('cash-advances.index');
    });

    // Same split as payroll: reaching a run and releasing it are different
    // jobs, and each control on these pages gates itself.
    Route::middleware('can:commissions.open')->group(function () {
        Route::livewire('/commissions', 'commissions.runs')->name('commissions.runs');
        Route::livewire('/commissions/runs/{run}', 'commissions.run-show')->name('commissions.run-show');

        Route::middleware('can:commissions.runs.manage')->group(function () {
            Route::livewire('/commissions/advances', 'commissions.advances')->name('commissions.advances');
        });
    });

    Route::middleware('can:bank_details.approve')->group(function () {
        Route::livewire('/bank-details', 'bank-details.index')->name('bank-details.index');
    });

    Route::middleware('can:regularizations.open')->group(function () {
        Route::livewire('/regularizations', 'employees.regularizations')->name('regularizations.index');
    });

    Route::middleware('can:reimbursements.view_all')->group(function () {
        Route::livewire('/reimbursements', 'reimbursements.index')->name('reimbursements.index');
    });

    // Pay for sales agents kept out of payroll runs. CEO/COO only.
    Route::middleware('can:payroll.agent_pay.manage')->group(function () {
        Route::livewire('/payroll/agent-pay', 'payroll.agent-pay')->name('payroll.agent-pay');
    });

    // Settling up with somebody who has left: 13th month earned to their last
    // day, less what they owe, held until clearance.
    Route::middleware('can:payroll.final_pay.manage')->group(function () {
        Route::livewire('/payroll/final-pay', 'payroll.final-pay')->name('payroll.final-pay');
        Route::livewire('/payroll/final-pay/{finalPay}', 'payroll.final-pay-slip')->name('payroll.final-pay-slip');
    });

    Route::middleware('can:payroll.settings.manage')->group(function () {
        Route::livewire('/payroll/settings', 'payroll.settings')->name('payroll.settings');
    });

    /*
     * Reaching a run, and releasing it, are two different jobs.
     *
     * Whoever only sends payslips out still has to open the run to press the
     * button, so these three ask payroll.open — which either permission
     * satisfies. Each page then gates its own controls, and every action
     * refuses on its own account rather than trusting the route.
     */
    Route::middleware('can:payroll.open')->group(function () {
        Route::livewire('/payroll', 'payroll.index')->name('payroll.index');
        Route::livewire('/payroll/runs/{run}', 'payroll.show')->name('payroll.show');
        Route::livewire('/payroll/payslips/{payslip}', 'payroll.payslip')->name('payroll.payslip');
    });

    // Nothing here is part of releasing payslips: the 13th month is its own
    // computation, and the register is the whole company's pay in one file.
    Route::middleware('can:payroll.runs.manage')->group(function () {
        Route::livewire('/payroll/13th-month', 'payroll.thirteenth-month')->name('payroll.thirteenth-month');
        Route::get('/payroll/runs/{run}/export', PayrollRegisterExportController::class)->name('payroll.export');
    });

    Route::middleware('can:cash.manage')->group(function () {
        Route::livewire('/money', 'cash.index')->name('cash.index');
        Route::get('/money/export', CashLedgerExportController::class)->name('cash.export');
    });

    Route::middleware('can:app.settings.manage')->group(function () {
        Route::livewire('/settings', 'settings')->name('settings');
    });

    Route::get('/maintenance/preview', MaintenancePreviewController::class)
        ->middleware('can:app.maintenance.manage')
        ->name('maintenance.preview');

    Route::middleware('can:reports.view')->group(function () {
        Route::livewire('/reports/attendance-summary', 'reports.attendance-summary')->name('reports.attendance-summary');
        Route::get('/reports/employees/export', EmployeeExportController::class)->name('reports.employees.export');
    });
});
