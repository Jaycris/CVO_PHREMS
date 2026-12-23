@props(['breakdown'])

{{--
    How a thirteenth month was worked out, payroll by payroll.

    Shared by the employee's own payslip and HR's view inside the run, so the
    two can never answer the same question differently.

    The earnings line above says only "13th month pay 2026", which is what the
    payment is but not why. This is the why: each payroll that counted toward
    it, the basic pay earned in each, and the division at the end. An employee
    can check it line by line against payslips they already hold.

    Nothing here is recomputed on the fly. The cutoff comes off the payslip's
    own snapshot, so a run told to stop at the end of November keeps explaining
    itself as the November run it was.

    Renders nothing at all when handed null, which is every ordinary payslip.
--}}

@if ($breakdown)
    <div class="overflow-hidden rounded-xl border border-neutral-200 dark:border-neutral-800">
        <div class="border-b border-neutral-200 bg-[#f8fafc] px-5 py-4 dark:border-neutral-800 dark:bg-neutral-800/50">
            {{-- Not "one twelfth of…", which was tried on the earnings line and
                 rejected for being unreadable. The table below ends on "Divided
                 by 12" and shows the arithmetic, so the heading only has to say
                 what is being divided. --}}
            <p class="text-[13px] font-bold text-[#0f172a] dark:text-white">How your 13th month pay was computed</p>
            <p class="mt-1 text-xs font-medium text-[#778599]">
                The basic pay you earned in {{ $breakdown['year'] }}, divided by 12.
            </p>
        </div>

        @if ($breakdown['partYear'])
            {{-- Said before the table, not after it.

                 The run stopped short of December, and an employee who adds up
                 their own payslips will find that out whether or not this is
                 here. Letting them discover it makes it a grievance; stating it
                 first, with the reason and what happens next, makes it a
                 schedule. So it leads.

                 Deliberately not styled as a warning. Nothing has gone wrong:
                 the 13th month is due by the 24th and December's payroll is not
                 paid until the 30th, so the law and the calendar simply do not
                 line up. An amber banner would tell the employee to be alarmed
                 about an ordinary piece of timing. --}}
            <div class="border-b border-neutral-200 bg-brand-50/60 px-5 py-4 dark:border-neutral-800 dark:bg-brand-900/15">
                <p class="text-xs font-bold text-brand-800 dark:text-brand-300">
                    This covers January to {{ $breakdown['coveredTo']->format('F') }}
                </p>
                <p class="mt-1 text-xs font-medium leading-5 text-[#526783] dark:text-neutral-300">
                    The 13th month is due by December 24, but December's payroll is not paid until the
                    end of the month — so it cannot be counted yet. Your December portion follows
                    separately once that payroll is complete.
                    @if (! $breakdown['settled'])
                        {{-- Untrue the moment a final pay has been taken off, and
                             that employee is shown the deduction in the table
                             below. Promising nothing was deducted while the next
                             panel subtracts something is worse than silence. --}}
                        Nothing has been deducted from this amount.
                    @endif
                </p>
            </div>
        @endif

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="border-b border-neutral-200 dark:border-neutral-800">
                        <th class="px-5 py-2 text-left text-[11px] font-bold uppercase tracking-wide text-[#778599]">Paid</th>
                        <th class="px-5 py-2 text-left text-[11px] font-bold uppercase tracking-wide text-[#778599]">Cutoff worked</th>
                        <th class="px-5 py-2 text-right text-[11px] font-bold uppercase tracking-wide text-[#778599]">Basic pay earned</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 dark:divide-neutral-800">
                    @foreach ($breakdown['rows'] as $row)
                        <tr>
                            <td class="whitespace-nowrap px-5 py-2 font-medium text-[#65758c] dark:text-neutral-300 tabular-nums">
                                {{ $row->payrollRun->pay_date->format('M j') }}
                            </td>
                            <td class="whitespace-nowrap px-5 py-2 font-medium text-[#778599] tabular-nums">
                                {{ $row->payrollRun->period_start->format('M j') }} – {{ $row->payrollRun->period_end->format('M j') }}
                            </td>
                            <td class="px-5 py-2 text-right font-medium text-[#0f172a] dark:text-white tabular-nums">
                                ₱{{ number_format((float) $row->basic_earned, 2) }}
                            </td>
                        </tr>
                    @endforeach

                    @if ($breakdown['opening'] > 0)
                        {{-- The months worked before this system kept payslips. Its
                             own line rather than folded into the total, because it
                             is the one figure here that was typed by hand and the
                             only one an employee cannot check against a slip. --}}
                        <tr>
                            <td colspan="2" class="px-5 py-2 font-medium text-[#65758c] dark:text-neutral-300">
                                Earlier {{ $breakdown['year'] }} months, recorded by HR
                            </td>
                            <td class="px-5 py-2 text-right font-medium text-[#0f172a] dark:text-white tabular-nums">
                                ₱{{ number_format($breakdown['opening'], 2) }}
                            </td>
                        </tr>
                    @endif

                    @if ($breakdown['settledBasic'] > 0)
                        {{-- Days worked after their last cutoff, recorded in a
                             final pay rather than on a payslip. Listed because an
                             employee checking this against their slips will not
                             find these anywhere else, and without the line the
                             total looks overstated.

                             "Recorded in", not "paid in": the settlement may not
                             have been released yet. The days were still worked,
                             and worked days are what a 13th month counts. --}}
                        <tr>
                            <td colspan="2" class="px-5 py-2 font-medium text-[#65758c] dark:text-neutral-300">
                                Days in your final pay{{ $breakdown['settledOn'] ? ', ' . $breakdown['settledOn']->format('M j') : '' }}
                            </td>
                            <td class="px-5 py-2 text-right font-medium text-[#0f172a] dark:text-white tabular-nums">
                                ₱{{ number_format($breakdown['settledBasic'], 2) }}
                            </td>
                        </tr>
                    @endif

                    <tr class="bg-[#f8fafc] dark:bg-neutral-800/50">
                        <td colspan="2" class="px-5 py-2 font-bold text-[#0f172a] dark:text-white">Total basic pay earned</td>
                        <td class="px-5 py-2 text-right font-bold text-[#0f172a] dark:text-white tabular-nums">
                            ₱{{ number_format($breakdown['total'], 2) }}
                        </td>
                    </tr>
                    <tr>
                        <td colspan="2" class="px-5 py-2 font-medium text-[#65758c] dark:text-neutral-300">Divided by 12</td>
                        {{-- The year's figure, not the payment, whenever the two
                             differ. A settlement is taken off on the next line and
                             the payment stated after it, so the arithmetic stays
                             readable top to bottom. --}}
                        <td class="px-5 py-2 text-right font-{{ $breakdown['settled'] > 0 ? 'medium text-[#0f172a] dark:text-white' : 'bold text-brand-700 dark:text-brand-400' }} tabular-nums">
                            ₱{{ number_format($breakdown['settled'] > 0 ? $breakdown['entitlement'] : $breakdown['paid'], 2) }}
                        </td>
                    </tr>

                    @if ($breakdown['settled'] > 0)
                        {{-- A rehire whose earlier final pay was released. That
                             payment already covered part of this year, so it comes
                             off — said out loud, because an employee who had it
                             quietly netted off would have no way to tell that from
                             being shorted.

                             Only a released settlement reaches here. One that is
                             merely cleared has paid nothing, and deducting it would
                             dock an employee for money they never received. --}}
                        <tr>
                            <td colspan="2" class="px-5 py-2 font-medium text-[#65758c] dark:text-neutral-300">
                                Less the 13th month already paid in your final pay
                            </td>
                            <td class="px-5 py-2 text-right font-medium text-[#0f172a] dark:text-white tabular-nums">
                                −₱{{ number_format($breakdown['settled'], 2) }}
                            </td>
                        </tr>
                        <tr class="bg-[#f8fafc] dark:bg-neutral-800/50">
                            <td colspan="2" class="px-5 py-2 font-bold text-[#0f172a] dark:text-white">Paid to you now</td>
                            <td class="px-5 py-2 text-right font-bold text-brand-700 dark:text-brand-400 tabular-nums">
                                ₱{{ number_format($breakdown['paid'], 2) }}
                            </td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>

        <div class="border-t border-neutral-200 px-5 py-3 dark:border-neutral-800">
            @if ($breakdown['differs'])
                {{-- A payroll was finalized after the run was computed, so the rows
                     above no longer add up to what was paid. Said plainly: the
                     payslip is the payment, and the difference is still owed. --}}
                <p class="text-xs font-medium text-amber-700 dark:text-amber-400">
                    A payroll was finalized after this was computed, so the rows above now come to
                    ₱{{ number_format(max(0, $breakdown['entitlement'] - $breakdown['settled']), 2) }}. The amount paid is
                    ₱{{ number_format($breakdown['paid'], 2) }}; the difference is still owed to you.
                </p>
            @endif

            <p class="{{ $breakdown['differs'] ? 'mt-2 ' : '' }}text-xs font-medium text-[#778599]">
                Basic pay only. Overtime, night differential, holiday premium, allowances and leave
                conversion are not part of a 13th month. Absences and unpaid leave already reduced the
                basic pay on each payslip above, so they reduce this too.
            </p>
        </div>
    </div>
@endif
