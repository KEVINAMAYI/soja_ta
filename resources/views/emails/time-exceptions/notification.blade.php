<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $requestTypeLabel }} request update</title>
</head>
<body style="margin:0;padding:24px;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#111827;">
<table width="100%" cellpadding="0" cellspacing="0" role="presentation">
    <tr>
        <td align="center">
            <table width="600" cellpadding="0" cellspacing="0" role="presentation"
                   style="width:100%;max-width:600px;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;">
                <tr>
                    <td style="padding:24px 32px;background:{{ $brandColor }};color:#ffffff;">
                        <p style="margin:0 0 6px;font-size:12px;letter-spacing:1px;text-transform:uppercase;">
                            {{ $organizationName }}
                        </p>
                        <h1 style="margin:0;font-size:22px;line-height:1.35;">{{ $requestTypeLabel }} request</h1>
                    </td>
                </tr>
                <tr>
                    <td style="padding:28px 32px;font-size:14px;line-height:1.6;">
                        <p style="margin:0 0 16px;">Hello{{ $recipientRole === 'employee' ? ' ' . $employeeName : '' }},</p>

                        @if ($event === 'requested')
                            <p style="margin:0 0 20px;"><strong>{{ $employeeName }}</strong> has submitted a {{ strtolower($requestTypeLabel) }} request. Please review the details and record your decision in the approval requests page.</p>
                        @elseif ($event === 'submitted')
                            <p style="margin:0 0 20px;">We have received your request. It is now pending approval. We will email you when its status changes.</p>
                        @elseif ($event === 'in_review')
                            <p style="margin:0 0 20px;">Your request was approved at level {{ $approvedLevel }} and has moved to level {{ $currentLevel }} for further review.</p>
                        @elseif ($event === 'approval_progress')
                            <p style="margin:0 0 20px;">Your request is still under review. {{ $approvalsReceived }} of {{ $approvalsNeeded }} required approvals have been recorded.</p>
                        @elseif ($event === 'decision_recorded')
                            @if ($decision === 'rejected')
                                <p style="margin:0 0 20px;">Your rejection decision for this request has been recorded.</p>
                            @elseif ($decision === 'approved' && $requestStatus === 'pending')
                                <p style="margin:0 0 20px;">Your approval decision has been recorded. The request remains pending while the approval process continues.</p>
                            @else
                                <p style="margin:0 0 20px;">Your approval decision has been recorded and the request is complete.</p>
                            @endif
                        @elseif ($event === 'approved')
                            <p style="margin:0 0 20px;">Your request has been approved. Please follow your normal attendance procedure for the approved date and time.</p>
                        @elseif ($event === 'rejected')
                            <p style="margin:0 0 20px;">Your request was not approved. Please contact your manager if you need clarification or want to discuss another arrangement.</p>
                        @endif

                        <table width="100%" cellpadding="0" cellspacing="0" role="presentation"
                               style="margin:0 0 20px;background:#f8fafc;border:1px solid #e5e7eb;border-radius:8px;">
                            <tr>
                                <td style="padding:16px 18px;">
                                    @if ($recipientRole === 'approver')
                                        <p style="margin:0 0 10px;"><strong>Employee:</strong> {{ $employeeName }}</p>
                                    @endif
                                    <p style="margin:0 0 10px;"><strong>Request:</strong> {{ $requestTypeLabel }}</p>
                                    @if ($requestCategory)
                                        <p style="margin:0 0 10px;"><strong>Category:</strong> {{ $requestCategory }}</p>
                                    @endif
                                    <p style="margin:0 0 10px;"><strong>Date:</strong> {{ $requestDate }}</p>
                                    <p style="margin:0 0 10px;"><strong>{{ $timeLabel }}:</strong> {{ $requestTime }}</p>
                                    <p style="margin:0;"><strong>Reason:</strong> {{ $reason }}</p>
                                </td>
                            </tr>
                        </table>

                        @if ($isEmergency && $emergencyProofDueAt)
                            <p style="margin:0 0 20px;padding:12px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;">
                                Emergency proof is due by <strong>{{ $emergencyProofDueAt }}</strong>.
                            </p>
                        @endif

                        @if ($event === 'requested' && $level)
                            <p style="margin:0 0 20px;">Approval level: <strong>{{ $level }}@if($totalLevels) of {{ $totalLevels }}@endif</strong>.</p>
                        @endif

                        @if ($comment)
                            <p style="margin:0 0 20px;padding:12px 14px;background:#f8fafc;border-left:3px solid {{ $brandColor }};">
                                <strong>{{ $recipientRole === 'approver' ? 'Your note' : 'Approver note' }}:</strong>
                                {{ $comment }}
                            </p>
                        @endif

                        @if ($qrCodePng)
                            <div style="margin:24px 0;text-align:center;">
                                <p style="margin:0 0 8px;font-weight:600;">Your active employee attendance QR code</p>
                                <img src="{{ $message->embedData($qrCodePng, 'employee-attendance-qr.png', 'image/png') }}"
                                     width="180" height="180" alt="Employee attendance QR code"
                                     style="display:inline-block;width:180px;height:180px;">
                                <p style="margin:8px 0 0;color:#6b7280;font-size:12px;">Keep this code private and use it only for attendance.</p>
                            </div>
                        @endif

                        <p style="margin:24px 0 0;color:#4b5563;">
                            Regards,<br>
                            <strong>{{ $organizationName }}</strong>
                        </p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:14px 32px;background:#f9fafb;color:#6b7280;text-align:center;font-size:12px;">
                        Automated time exception notification from {{ $organizationName }}.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
