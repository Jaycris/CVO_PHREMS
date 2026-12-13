<?php

/*
|--------------------------------------------------------------------------
| Permission catalogue
|--------------------------------------------------------------------------
|
| Access has three separate layers, and it helps to keep them straight:
|
|   Role      Admin or Employee. The access tier — whether a user can hold
|             administrative permissions at all. Nothing more.
|
|   Position  The job title (Human Resources, Accountant, Team Leader). Carries
|             the default permission set for everyone doing that job, so a new
|             HR hire is set up by assigning the position, not by ticking boxes.
|
|   Permission  What may actually be opened or done. Granted to a position, and
|             optionally to one user on top of their position's set.
|
| An Employee-tier user has no administrative permissions no matter what
| position they hold. Self-service pages — own profile, own attendance, filing
| leave, overtime and cash advance — are open to every signed-in user and are
| deliberately not listed here.
|
| Adding a permission here and reseeding makes it appear in the Positions and
| Users screens automatically.
|
*/

return [

    'groups' => [

        'Organization' => [
            'org.departments.manage' => 'Departments — add, edit and remove',
            'org.positions.manage' => 'Positions — add, edit and set what each position may access',
            // Reading the noticeboard needs no permission — everybody does.
            // This is the permission to write on it, which is a different
            // thing: a notice goes on every employee's dashboard.
            'announcements.manage' => 'Announcements — post company news, reminders and events',
        ],

        'People' => [
            'recruitment.manage' => 'Recruitment — open roles, applicants and hiring',
            'employees.manage' => 'Employees — view the directory, onboard and edit records',
            /*
             * Kept apart from employees.manage on purpose, like
             * leave.opening_balance.manage. Regular status decides whether
             * leave is paid and who receives a year of credits every
             * 1 January, so it is a decision rather than an edit.
             */
            'employees.regularize' => 'Regularization — approve or decline making an employee Regular (give this to the CEO or COO)',
            'employees.birthdays.notify' => 'Birthdays — be told a week before an employee\'s birthday, and by text the day before (give this to HR, the CEO and the COO)',
            'users.manage' => 'Users — create sign-in accounts and grant access',
        ],

        'Time & Attendance' => [
            'schedules.manage' => 'Work Schedules — create and assign shifts',
            'holidays.manage' => 'Holidays — keep the yearly list of holidays that payroll reads',
            'attendance.view_all' => 'DTR — view everyone\'s daily time records',
            'attendance.manage' => 'DTR — correct a time in or time out, and reopen a day for punching',
            'attendance.offsite.manage' => 'Off-Site Work — mark days staff worked away from the clock, such as an exhibit',
            'attendance.networks.manage' => 'Office Networks — set which connections on-site staff may clock in from',
            'overtime.view_all' => 'Overtime — view all filings across the company',
        ],

        'Requests' => [
            'requests.view_all' => 'Requests — view every request, and decide those from employees with no manager',
            'requests.types.manage' => 'Request Types — add and edit the kinds of request employees can file',
            // For the manager who is away, or simply slow. Their name still
            // shows as the manager; the decision records who really made it,
            // and they are told it happened.
            'requests.decide_any' => 'Requests — decide any request, including ones waiting on a manager (CEO/COO)',
        ],

        'Leave' => [
            'leave.types.manage' => 'Leave Types — configure entitlements and accrual',
            'leave.view_all' => 'Leave — view all requests across the company',
            'leave.approve' => 'Leave — give final approval',
            // Meant for the CEO or COO, like bank_details.approve, and kept
            // apart from leave.types.manage on purpose: setting a starting
            // balance decides how many days somebody arrives with, and
            // vacation leave turns into cash at year end.
            'leave.opening_balance.manage' => 'Leave — set an employee\'s starting balance from before PHREMS (CEO/COO)',
        ],

        'Cash Advance' => [
            'cash_advances.view_all' => 'Cash Advance — view all requests and be notified of each one',
            'cash_advances.amend' => 'Cash Advance — change the amount and deduction plan on a pending request',
            'cash_advances.approve' => 'Cash Advance — give final approval and release the money',
            'cash_advances.manage' => 'Advance Register — record advances directly, pause and cancel them',
        ],

        'Commissions' => [
            'commissions.view_all' => 'Commission Slips — open and print any agent\'s slip',
            'commissions.runs.manage' => 'Commission Runs — open a month and compute it from the CRM',
            'commissions.runs.finalize' => 'Commission Runs — lock the figures and send the slips to agents',
            /*
             * The commission twin of payroll.payslips.send, and separate for
             * the same reason: releasing slips somebody else has locked is a
             * different job from deciding the figures. Without this, letting HR
             * press Send meant granting commissions.runs.finalize, which also
             * locks a run and reopens one.
             */
            'commissions.slips.send' => 'Commission Slips — send locked slips out to agents (does not allow computing or locking a run)',
        ],

        'Bank Details' => [
            'bank_details.approve' => 'Bank Details — decide changes to where an employee\'s salary is paid (give this to the CEO or COO)',
            'bank_details.notify' => 'Bank Details — be told when someone\'s payout account changes, without deciding it (give this to HR and Accounting)',
        ],

        'Reimbursements' => [
            'reimbursements.approve' => 'Reimbursements — approve what the company pays back for expenses',
            'reimbursements.view_all' => 'Reimbursements — view every claim across the company',
        ],

        'Payroll' => [
            'payroll.runs.manage' => 'Payroll — open a run, compute it and review the payslips',
            'payroll.runs.finalize' => 'Payroll — lock the figures and mark a run as paid',
            'payroll.runs.unlock' => 'Payroll — reopen a run that was already locked',
            /*
             * Deliberately separate from payroll.runs.manage, so HR can release
             * payslips the CEO or COO has already locked without also being
             * able to open a run, recompute it, or change what anybody is paid.
             *
             * Holding only this still shows the figures — you cannot sensibly
             * send a payslip you are not allowed to look at — but every control
             * that changes one stays hidden and refuses if called anyway.
             */
            'payroll.payslips.send' => 'Payroll — send finalized payslips out to employees (does not allow running payroll)',
            'payroll.agent_pay.manage' => 'Agent Pay — record pay for agents kept out of payroll, and send their pay slip (CEO/COO)',
            'payroll.final_pay.manage' => 'Final Pay — settle what somebody is owed after they leave, hold it for clearance and release it',
            'payroll.settings.manage' => 'Payroll Settings — government contribution rates, which cutoff they come out of, and company payroll policy',
        ],

        'Company Money' => [
            'cash.manage' => 'Money In & Out — record what the company received and paid, and see the totals',
        ],

        'Reports' => [
            'reports.view' => 'Reports — attendance summary and exports',
        ],

        'System' => [
            'app.settings.manage' => 'System Settings — app-wide display options',
            /*
             * Meant for the CEO or COO, like bank_details.approve and
             * leave.opening_balance.manage, and kept apart from
             * app.settings.manage on purpose: the page size applies to every
             * table for every person in the company, so it is not something an
             * administrator changes on somebody's behalf on a Tuesday.
             */
            'app.settings.pagination.manage' => 'Settings — change how many rows every table shows (CEO/COO)',
            // Whoever holds it also keeps using PHREMS while it is switched off.
            'app.maintenance.manage' => 'Maintenance — switch PHREMS off for everyone else and back on (CEO/COO)',
        ],

    ],

];
