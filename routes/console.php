<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('leave:run-monthly-accrual')->dailyAt('01:00');

/*
 * Before the accrual, deliberately. An approval dated today should be Regular
 * by the time anything counts who is Regular — and on 1 January that count
 * hands out a year of leave credits.
 */
Schedule::command('employees:apply-regularizations')
    ->dailyAt('00:30')
    ->withoutOverlapping();

// Morning rather than overnight: a birthday reminder landing at 1am is read
// at the same time as everything else and buried by it.
Schedule::command('employees:notify-birthdays')
    ->dailyAt('08:00')
    ->withoutOverlapping();

// Whether to come in tomorrow is everybody's question, so this one goes to
// the whole company rather than to HR.
Schedule::command('holidays:notify-upcoming')
    ->dailyAt('08:05')
    ->withoutOverlapping();
Schedule::command('leave:run-annual-reset')->yearlyOn(1, 1, '01:30');

// Picks up payslips whose send was cut short — a mail outage mid-batch
// finishes itself rather than leaving half the company unnotified. Only
// unsent ones are touched, so this never mails anybody twice.
//
// Nothing here computes, finalises or pays. Money moves only when a human
// clicks.
Schedule::command('payroll:notify-payslips')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Shared hosting has no persistent queue worker, so the scheduler drains the
// queue instead. --stop-when-empty keeps each run short; withoutOverlapping
// stops a slow batch from stacking workers on top of each other.
//
// The connection is named rather than left to QUEUE_CONNECTION on purpose.
// Three onboarding emails were once queued while that setting said "database",
// then it was changed to "sync" — which sends immediately but never looks in
// the jobs table again. The three already sitting there were stranded, and
// PHREMS had reported all three as sent. Naming the connection means anything
// that reaches that table gets delivered, whichever way the setting is left.
Schedule::command('queue:work database --stop-when-empty --max-time=55 --tries=3')
    ->everyMinute()
    ->withoutOverlapping();
