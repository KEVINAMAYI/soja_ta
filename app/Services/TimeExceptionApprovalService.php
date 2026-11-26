<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\TimeExceptionApprovalLog;
use App\Models\TimeExceptionRequest;
use App\Models\User;
use App\Notifications\TimeExceptionNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class TimeExceptionApprovalService
{
    public function scopeApprovableRequests(Builder $query, User $actor): Builder
    {
        return $query->where('status', 'pending')->whereHas('approvalLogs', function ($logs) use ($actor) {
            $logs->where('status', 'pending')->where(function ($approvers) use ($actor) {
                $approvers->where(function ($users) use ($actor) {
                    $users->where('approver_type', 'user')
                        ->where(function ($ids) use ($actor) {
                            $ids->where(function ($candidate) use ($actor) {
                                $candidate->where('approver_user_id', $actor->id)
                                    ->orWhereJsonContains('approver_user_ids', (int) $actor->id);
                            })->where(function ($eligible) use ($actor) {
                                $eligible->where('approver_rule', '!=', 'all_approve')
                                    ->orWhereJsonDoesntContain('actioned_user_ids', (int) $actor->id);
                            });
                        });
                });

                if ($actor->employee?->job_title_id) {
                    $approvers->orWhere(function ($role) use ($actor) {
                        $role->where('approver_type', 'role')
                            ->where(function ($direct) use ($actor) {
                                $direct->where('approver_user_id', $actor->id)
                                    ->orWhere(function ($title) use ($actor) {
                                        $title->whereNull('approver_user_id')
                                            ->where('approver_role', $actor->employee->job_title_id);
                                    });
                            });
                    });
                }
            });
        });
    }

    public function hasAnyPendingApprovalFor(User $actor, int $organizationId): bool
    {
        $query = TimeExceptionRequest::where('organization_id', $organizationId);

        return $this->scopeApprovableRequests($query, $actor)->exists();
    }

    public function start(TimeExceptionRequest $request): TimeExceptionRequest
    {
        $settings = LeaveApprovalSettings::get($request->organization_id, $request->department_id);
        $firstLevel = LeaveApprovalSettings::firstEnabledLevel($settings);

        if ($firstLevel === null) {
            return $this->rejectWithoutApprover($request);
        }

        $request->update([
            'current_level' => $firstLevel,
            'total_levels' => collect($settings['levels'])->where('enabled', true)->count(),
        ]);

        $request = $this->openLevel($request, $firstLevel, $settings);

        if ($request->isPending()) {
            $this->notifyEmployee($request->fresh(['employee.organization']), 'submitted');
        }

        return $request;
    }

    public function canAct(TimeExceptionRequest $request, User $actor): bool
    {
        $log = $request->activeApprovalLog;

        return $log ? $this->matchesApprover($actor, $log) : false;
    }

    public function action(TimeExceptionRequest $request, User $actor, string $action, ?string $notes = null): TimeExceptionRequest
    {
        if (! $request->isPending()) {
            throw new \RuntimeException('This request has already been resolved.');
        }

        $activeLog = $request->activeApprovalLog;
        if (! $activeLog || ! $this->matchesApprover($actor, $activeLog)) {
            throw new \RuntimeException('You are not authorized to action this approval level.');
        }

        if ($action === 'reject') {
            DB::transaction(function () use ($request, $activeLog, $actor, $notes) {
                $activeLog->update([
                    'status' => 'rejected',
                    'closed_at' => now(),
                    'actioned_by' => $actor->id,
                    'notes' => $notes,
                ]);
                $request->update([
                    'status' => 'rejected',
                    'resolved_at' => now(),
                    'resolved_by' => $actor->id,
                    'notes' => $notes,
                ]);
            });

            $request = $request->fresh(['employee.organization']);
            $this->notifyApproverDecision($request, $actor, 'rejected', $notes, ['status' => 'rejected']);
            $this->notifyEmployee($request, 'rejected', $notes);

            return $request->fresh(['employee', 'approvalLogs']);
        }

        if ($activeLog->approver_type === 'user' && $activeLog->approver_rule === 'all_approve') {
            $actionedIds = array_values(array_unique(array_merge($activeLog->actioned_user_ids ?? [], [$actor->id])));
            $activeLog->update(['actioned_user_ids' => $actionedIds]);

            if (count($actionedIds) < count($activeLog->approver_user_ids ?? [])) {
                $this->notifyApproverDecision($request, $actor, 'approved', $notes, [
                    'status' => 'pending',
                    'approvalsReceived' => count($actionedIds),
                    'approvalsNeeded' => count($activeLog->approver_user_ids ?? []),
                ]);
                $this->notifyEmployee(
                    $request->fresh(['employee.organization']),
                    'approval_progress',
                    $notes,
                    [
                        'approvalsReceived' => count($actionedIds),
                        'approvalsNeeded' => count($activeLog->approver_user_ids ?? []),
                    ],
                );

                return $request->fresh(['employee', 'approvalLogs']);
            }
        }

        $settings = LeaveApprovalSettings::get($request->organization_id, $request->department_id);

        $updatedRequest = DB::transaction(function () use ($request, $activeLog, $actor, $notes, $settings) {
            $activeLog->update([
                'status' => 'approved',
                'closed_at' => now(),
                'actioned_by' => $actor->id,
                'notes' => $notes,
            ]);

            $nextLevel = $this->nextLevel($request, $activeLog->level_number, $settings);
            if ($nextLevel !== null) {
                return $this->openLevel($request, $nextLevel, $settings);
            }

            $request->update([
                'status' => 'approved',
                'resolved_at' => now(),
                'resolved_by' => $actor->id,
                'notes' => $notes,
            ]);
            $this->notifyEmployee($request->fresh(['employee.organization']), 'approved', $notes);

            return $request->fresh(['employee', 'approvalLogs']);
        });

        $this->notifyApproverDecision(
            $updatedRequest->fresh(['employee.organization']),
            $actor,
            'approved',
            $notes,
            [
                'status' => $updatedRequest->status,
                'approvedLevel' => $activeLog->level_number,
                'currentLevel' => $updatedRequest->current_level,
            ],
        );

        if ($updatedRequest->isPending()) {
            $this->notifyEmployee(
                $updatedRequest->fresh(['employee.organization']),
                'in_review',
                $notes,
                [
                    'approvedLevel' => $activeLog->level_number,
                    'currentLevel' => $updatedRequest->current_level,
                    'totalLevels' => $updatedRequest->total_levels,
                ],
            );
        }

        return $updatedRequest;
    }

    private function openLevel(TimeExceptionRequest $request, int $level, array $settings): TimeExceptionRequest
    {
        $config = $settings['levels'][$level - 1] ?? null;
        if (! $config || empty($config['enabled'])) {
            $nextLevel = $this->nextLevel($request, $level, $settings);

            return $nextLevel ? $this->openLevel($request, $nextLevel, $settings) : $this->approveWithoutFurtherLevel($request);
        }

        $previousLog = $request->approvalLogs()->where('status', 'approved')->latest('level_number')->first();
        $sourceEmployee = $previousLog?->actionedBy?->employee ?? $request->employee;
        $approverUserId = null;
        $approverRole = null;
        $approverUserIds = [];

        if ($config['approver_type'] === 'role') {
            $supervisor = $sourceEmployee?->reportsTo;
            $approverUserId = $supervisor?->user_id;
            $approverRole = $supervisor?->job_title_id ?? $sourceEmployee?->reports_to_job_title_id;

            if (! $approverRole && ! $approverUserId) {
                if ($level > 1) {
                    return $this->approveWithoutFurtherLevel($request);
                }

                return $this->rejectWithoutApprover($request);
            }
        } else {
            $approverUserIds = array_values(array_unique(array_filter(array_map(
                static fn ($id) => is_numeric($id) ? (int) $id : null,
                $config['approver_user_ids'] ?? []
            ))));
            if (! $approverUserIds && ! empty($config['approver_user_id']) && is_numeric($config['approver_user_id'])) {
                $approverUserIds[] = (int) $config['approver_user_id'];
            }

            if (! $approverUserIds) {
                return $this->rejectWithoutApprover($request);
            }
            $approverUserId = $approverUserIds[0];
        }

        $log = TimeExceptionApprovalLog::create([
            'time_exception_request_id' => $request->id,
            'level_number' => $level,
            'approver_type' => $config['approver_type'],
            'approver_role' => $approverRole,
            'approver_user_id' => $approverUserId,
            'approver_user_ids' => $approverUserIds,
            'actioned_user_ids' => [],
            'approver_rule' => $config['approver_rule'] ?? 'anyone_approve',
            'status' => 'pending',
            'opened_at' => now(),
        ]);

        $request->update(['current_level' => $level]);
        $this->notifyApprovers($request->fresh(['employee.organization']), $log, $config);

        return $request->fresh(['employee', 'activeApprovalLog', 'approvalLogs']);
    }

    private function nextLevel(TimeExceptionRequest $request, int $fromLevel, array $settings): ?int
    {
        $current = $settings['levels'][$fromLevel - 1] ?? null;
        if ($current && ! empty($current['enabled']) && $current['approver_type'] === 'role') {
            if ($fromLevel >= 3) {
                return null;
            }

            return $request->employee?->reports_to_job_title_id ? $fromLevel + 1 : null;
        }

        for ($index = $fromLevel; $index < 3; $index++) {
            if (! empty($settings['levels'][$index]['enabled'])) {
                return $index + 1;
            }
        }

        return null;
    }

    private function matchesApprover(User $actor, TimeExceptionApprovalLog $log): bool
    {
        if ($log->approver_type === 'role') {
            if ($log->approver_user_id) {
                return $actor->id === $log->approver_user_id;
            }

            return (string) $actor->employee?->job_title_id === (string) $log->approver_role;
        }

        if ($log->approver_rule === 'all_approve'
            && in_array((int) $actor->id, array_map('intval', $log->actioned_user_ids ?? []), true)) {
            return false;
        }

        $ids = array_map('intval', $log->approver_user_ids ?? []);
        if ($log->approver_user_id) {
            $ids[] = (int) $log->approver_user_id;
        }

        return in_array((int) $actor->id, $ids, true);
    }

    private function rejectWithoutApprover(TimeExceptionRequest $request): TimeExceptionRequest
    {
        $message = 'No approver is configured for this request.';
        $request->update(['status' => 'rejected', 'resolved_at' => now(), 'notes' => $message]);
        $this->notifyEmployee($request->fresh(['employee.organization']), 'rejected', $message);

        return $request->fresh(['employee', 'approvalLogs']);
    }

    private function approveWithoutFurtherLevel(TimeExceptionRequest $request): TimeExceptionRequest
    {
        $request->update(['status' => 'approved', 'resolved_at' => now()]);
        $this->notifyEmployee($request->fresh(['employee.organization']), 'approved');

        return $request->fresh(['employee', 'approvalLogs']);
    }

    private function notifyApprovers(TimeExceptionRequest $request, TimeExceptionApprovalLog $log, array $config): void
    {
        if ($log->approver_type === 'user') {
            $recipients = User::whereIn('id', $log->approver_user_ids ?? [])->pluck('email')->filter()->all();
        } else {
            $employees = Employee::where('organization_id', $request->organization_id)
                ->where('job_title_id', $log->approver_role);

            if ($log->approver_user_id) {
                $employees->where('user_id', $log->approver_user_id);
            }

            $recipients = $employees->pluck('email')->filter()->all();
        }

        if (! empty($config['notify_email'])) {
            $recipients = array_merge($recipients, array_filter($config['notify_email_addresses'] ?? []));
        }

        foreach (array_unique($recipients) as $email) {
            Notification::route('mail', $email)->notify(new TimeExceptionNotification($request, 'requested', null, 'approver'));
        }

        if (! $recipients) {
            Log::warning('No email recipients found for time exception approval', [
                'time_exception_request_id' => $request->id,
                'level' => $log->level_number,
            ]);
        }
    }

    private function notifyApproverDecision(
        TimeExceptionRequest $request,
        User $approver,
        string $decision,
        ?string $comment = null,
        array $context = [],
    ): void {
        if (! $approver->email) {
            Log::warning('No email found for time exception approver', [
                'time_exception_request_id' => $request->id,
                'approver_id' => $approver->id,
            ]);

            return;
        }

        Notification::route('mail', $approver->email)->notify(new TimeExceptionNotification(
            $request,
            'decision_recorded',
            $comment,
            'approver',
            ['decision' => $decision] + $context,
        ));
    }

    private function notifyEmployee(
        TimeExceptionRequest $request,
        string $event,
        ?string $comment = null,
        array $context = [],
    ): void {
        $request->loadMissing('employee.user');
        $email = $request->employee?->email ?? $request->employee?->user?->email;

        if (! $email) {
            Log::warning('No email found for time exception requester', [
                'time_exception_request_id' => $request->id,
                'employee_id' => $request->employee_id,
            ]);

            return;
        }

        Notification::route('mail', $email)->notify(new TimeExceptionNotification(
            $request,
            $event,
            $comment,
            'employee',
            $context,
        ));
    }
}
