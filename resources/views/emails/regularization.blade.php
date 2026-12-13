@php
    $logoPath = public_path('images/CreativeVision-email-logo.png');
    $logoSrc = isset($message) && file_exists($logoPath)
        ? $message->embed($logoPath)
        : asset('images/CreativeVision-email-logo.png');

    $green = ($tone ?? 'green') === 'green';
    $accent = $green ? '#157a52' : '#b45309';
    $accentSoft = $green ? '#ecfdf5' : '#fffbeb';
    $accentBorder = $green ? '#a7f3d0' : '#fde68a';

    $employee = $regularization->employee;
    $employeeName = $employee?->fullName() ?: $employee?->employee_id;
@endphp

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0; padding:0; background:#f1f5f9; font-family:Arial, Helvetica, sans-serif; color:#0f172a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f1f5f9; padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px; margin:0 0 18px;">
                    <tr>
                        <td align="center">
                            <img src="{{ $logoSrc }}" alt="CreatiVision Outsourcing" width="160" style="display:block; max-width:160px; width:100%; height:auto;">
                        </td>
                    </tr>
                </table>

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:640px; overflow:hidden; border-radius:18px; background:#ffffff; border:1px solid #dbe3ee;">
                    <tr>
                        <td style="padding:34px 38px; background:linear-gradient(135deg,#020617 0%,#0f172a 52%,#052e23 100%);">
                            <p style="margin:0 0 12px; color:#a7f3d0; font-size:12px; font-weight:700; letter-spacing:3px; text-transform:uppercase;">Regularization</p>
                            <h1 style="margin:0; color:#ffffff; font-size:28px; line-height:1.25; font-weight:800;">{{ $headline }}</h1>
                            <p style="margin:12px 0 0; color:#cbd5e1; font-size:15px; line-height:1.7;">{{ $heading }}</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:38px;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 26px; border-radius:12px; background:{{ $accentSoft }}; border:1px solid {{ $accentBorder }};">
                                <tr>
                                    <td style="padding:18px 20px;">
                                        <p style="margin:0; color:{{ $accent }}; font-size:17px; line-height:1.6; font-weight:700;">{{ $summary }}</p>
                                    </td>
                                </tr>
                            </table>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 8px;">
                                @if ($employeeName)
                                    <tr>
                                        <td style="padding:6px 0; color:#64748b; font-size:14px; width:180px;">Employee</td>
                                        <td style="padding:6px 0; color:#0f172a; font-size:15px; font-weight:700;">{{ $employeeName }}</td>
                                    </tr>
                                @endif
                                @if ($employee?->employee_id)
                                    <tr>
                                        <td style="padding:6px 0; color:#64748b; font-size:14px;">Employee ID</td>
                                        <td style="padding:6px 0; color:#334155; font-size:15px;">{{ $employee->employee_id }}</td>
                                    </tr>
                                @endif
                                @if ($employee?->hire_date)
                                    <tr>
                                        <td style="padding:6px 0; color:#64748b; font-size:14px;">Hired</td>
                                        <td style="padding:6px 0; color:#334155; font-size:15px;">{{ $employee->hire_date->format('F j, Y') }}</td>
                                    </tr>
                                @endif
                                @if ($regularization->effective_date)
                                    <tr>
                                        <td style="padding:6px 0; color:#64748b; font-size:14px;">Effective</td>
                                        <td style="padding:6px 0; color:#334155; font-size:15px;">{{ $regularization->effective_date->format('F j, Y') }}</td>
                                    </tr>
                                @endif
                            </table>

                            @if ($regularization->recommendation_note)
                                <p style="margin:18px 0 0; color:#475569; font-size:15px; line-height:1.7;">
                                    <strong style="color:#0f172a;">Recommendation:</strong> {{ $regularization->recommendation_note }}
                                </p>
                            @endif

                            @if ($regularization->decision_note)
                                <p style="margin:12px 0 0; color:#475569; font-size:15px; line-height:1.7;">
                                    <strong style="color:#0f172a;">Note:</strong> {{ $regularization->decision_note }}
                                </p>
                            @endif

                            <table role="presentation" cellspacing="0" cellpadding="0" style="margin:30px 0;">
                                <tr>
                                    <td style="border-radius:12px; background:#157a52;">
                                        <a href="{{ $url }}" style="display:inline-block; padding:14px 24px; color:#ffffff; font-size:15px; font-weight:700; text-decoration:none; border-radius:12px;">{{ $action }}</a>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin:0; color:#475569; font-size:15px; line-height:1.7;">Regards,<br><strong style="color:#0f172a;">PHREMS</strong></p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 38px; background:#f8fafc; border-top:1px solid #e2e8f0;">
                            <p style="margin:0; color:#64748b; font-size:12px; line-height:1.6;">If the button does not work, copy and paste this link into your browser:<br><a href="{{ $url }}" style="color:#157a52; word-break:break-all;">{{ $url }}</a></p>
                        </td>
                    </tr>
                </table>

                <p style="max-width:640px; margin:18px auto 0; color:#94a3b8; font-size:11px; line-height:1.6; text-align:center;">This is an automated notice from PHREMS.</p>
            </td>
        </tr>
    </table>
</body>
</html>
