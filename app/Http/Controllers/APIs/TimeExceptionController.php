<?php

namespace App\Http\Controllers\APIs;

use App\Http\Controllers\Controller;
use App\Models\TimeExceptionApprovalLog;
use App\Models\TimeExceptionRequest;
use App\Services\LeaveApprovalSettings;
use App\Services\TimeExceptionApprovalService;
use App\Services\TimeExceptionPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TimeExceptionController extends Controller
{
    public function requestTypes(Request $request)
    {
        $employee = $request->user()->employee;
        if (!$employee) {
            return response()->json(['code' => 1003, 'message' => 'No employee profile found.'], 404);
        }

        $policy = TimeExceptionPolicy::get($employee->organization_id);

        return response()->json([
            'code' => 1000,
            'message' => 'Time exception request types retrieved successfully.',
            'data' => array_values($policy['request_types'] ?? []),
        ]);
    }

    public function store(Request $request)
    {
        $employee = $request->user()->employee;
        if (!$employee) {
            return response()->json(['code' => 1003, 'message' => 'No employee profile found.'], 404);
        }

        $policy = TimeExceptionPolicy::get($employee->organization_id);
        $validator = Validator::make($request->all(), [
            'type' => 'required|in:late_arrival,early_leave',
            'date' => 'required|date',
            'time' => 'required|date_format:H:i',
            'request_type' => 'required|string|max:255|exits:',
            'reason' => 'required|string|max:2000',
            'is_emergency' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'code' => 1003,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $requestType = $validated['request_type'] ?? null;
        $requestTypeConfig = collect($policy['request_types'] ?? [])->firstWhere('name', $requestType);
        $isEmergency = (bool) ($requestTypeConfig['emergency'] ?? ($validated['is_emergency'] ?? false));

        if ($requestType && !$requestTypeConfig) {
            return response()->json(['code' => 1003, 'message' => 'The selected request type is not available.'], 422);
        }

        if (!empty($validated['is_emergency']) && $requestTypeConfig && empty($requestTypeConfig['emergency'])) {
            return response()->json(['code' => 1003, 'message' => 'This request type cannot be marked as an emergency.'], 422);
        }

        $requestedAt = \Illuminate\Support\Carbon::parse($validated['date'] . ' ' . $validated['time']);
        $noticeMinutes = $this->noticeMinutes($policy);
        if ($isEmergency && !empty($policy['emergency_skip_notice'])) {
            $filingCutoff = now()->subHours((int) ($policy['emergency_filing_hours'] ?? 24));
            if ($requestedAt->lt($filingCutoff)) {
                return response()->json(['code' => 1003, 'message' => 'The emergency request is outside the filing window.'], 422);
            }
        } elseif (($policy['advance_notice'] ?? '120') === 'prev'
            ? now()->gt($requestedAt->copy()->startOfDay()->subSecond())
            : $requestedAt->lt(now()->addMinutes($noticeMinutes))) {
            return response()->json(['code' => 1003, 'message' => 'This request does not meet the advance notice policy.'], 422);
        }

        $monthlyLimit = $this->monthlyLimit($policy);
        if ($monthlyLimit !== null && !($isEmergency && !empty($policy['emergency_exempt_limit']))) {
            $monthStart = now()->startOfMonth();
            $requestsThisMonth = TimeExceptionRequest::where('employee_id', $employee->id)
                ->whereBetween('submitted_at', [$monthStart, $monthStart->copy()->endOfMonth()])
                ->count();

            if ($requestsThisMonth >= $monthlyLimit) {
                return response()->json(['code' => 1003, 'message' => 'You have reached the monthly time exception request limit.'], 422);
            }
        }

        $timeException = TimeExceptionRequest::create([
            'organization_id' => $employee->organization_id,
            'employee_id' => $employee->id,
            'department_id' => $employee->department_id,
            'type' => $validated['type'],
            'date' => $validated['date'],
            'time' => $validated['time'],
            'request_type' => $requestType,
            'reason' => $validated['reason'],
            'is_emergency' => $isEmergency,
            'emergency_proof_due_at' => $isEmergency
                ? now()->addDays((int) ($policy['emergency_proof_days'] ?? 3))
                : null,
            'submitted_at' => now(),
        ]);

        $timeException = app(TimeExceptionApprovalService::class)->start($timeException);

        return response()->json([
            'code' => 1000,
            'message' => 'Time exception request submitted successfully.',
            'data' => $this->formatRequest($timeException),
        ], 201);
    }

    public function index(Request $request)
    {
        $employee = $request->user()->employee;
        if (!$employee) {
            return response()->json(['code' => 1003, 'message' => 'No employee profile found.'], 404);
        }

        $user = $request->user();
        $canViewAll = $user->can('view-employees') || $user->can('approve-leave-requests');
        $query = TimeExceptionRequest::with(['employee.department', 'activeApprovalLog', 'resolvedBy'])
            ->where('organization_id', $employee->organization_id);

        if (!$canViewAll) {
            app(TimeExceptionApprovalService::class)->scopeApprovableRequests($query, $user);
        }

        if ($request->filled('status')) {
            $request->validate(['status' => 'in:pending,approved,rejected']);
            $query->where('status', $request->status);
        }

        $request->validate(['per_page' => 'sometimes|integer|min:1|max:100']);
        $requests = $query->orderByDesc('submitted_at')->paginate((int) $request->input('per_page', 20));

        return response()->json([
            'code' => 1000,
            'message' => 'Time exception requests retrieved successfully.',
            'data' => $requests->getCollection()->map(fn ($item) => $this->formatRequest($item))->values(),
            'meta' => [
                'total' => $requests->total(),
                'per_page' => $requests->perPage(),
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
            ],
        ]);
    }

    public function myRequests(Request $request)
    {
        $employee = $request->user()->employee;
        if (!$employee) {
            return response()->json(['code' => 1003, 'message' => 'No employee profile found.'], 404);
        }

        $query = TimeExceptionRequest::with(['activeApprovalLog', 'resolvedBy'])
            ->where('employee_id', $employee->id);
        if ($request->filled('status')) {
            $request->validate(['status' => 'in:pending,approved,rejected']);
            $query->where('status', $request->status);
        }

        $request->validate(['per_page' => 'sometimes|integer|min:1|max:100']);
        $requests = $query->orderByDesc('submitted_at')->paginate((int) $request->input('per_page', 20));

        return response()->json([
            'code' => 1000,
            'message' => 'Your time exception requests retrieved successfully.',
            'data' => $requests->getCollection()->map(fn ($item) => $this->formatRequest($item))->values(),
            'meta' => [
                'total' => $requests->total(),
                'per_page' => $requests->perPage(),
                'current_page' => $requests->currentPage(),
                'last_page' => $requests->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $employee = $request->user()->employee;
        if (!$employee) {
            return response()->json(['code' => 1003, 'message' => 'No employee profile found.'], 404);
        }

        $timeException = TimeExceptionRequest::with(['employee.department', 'approvalLogs.actionedBy', 'resolvedBy'])
            ->where('organization_id', $employee->organization_id)
            ->find($id);
        if (!$timeException) {
            return response()->json(['code' => 1003, 'message' => 'Request not found.'], 404);
        }

        $user = $request->user();
        $isOwner = $timeException->employee_id === $employee->id;
        $canViewAll = $user->can('view-employees') || $user->can('approve-leave-requests');
        if (!$isOwner && !$canViewAll && !app(TimeExceptionApprovalService::class)->canAct($timeException, $user)) {
            return response()->json(['code' => 1003, 'message' => 'You do not have permission to view this request.'], 403);
        }

        return response()->json([
            'code' => 1000,
            'message' => 'Time exception request retrieved successfully.',
            'data' => $this->formatRequest($timeException, true),
        ]);
    }

    public function approve(Request $request, int $id)
    {
        return $this->action($request, $id, 'approve');
    }

    public function reject(Request $request, int $id)
    {
        return $this->action($request, $id, 'reject');
    }

    private function action(Request $request, int $id, string $action)
    {
        $validated = $request->validate([
            'notes' => $action === 'reject' ? 'required|string|max:500' : 'nullable|string|max:500',
        ]);

        $employee = $request->user()->employee;
        if (!$employee) {
            return response()->json(['code' => 1003, 'message' => 'No employee profile found.'], 404);
        }

        $timeException = TimeExceptionRequest::with(['employee', 'activeApprovalLog'])
            ->where('organization_id', $employee->organization_id)
            ->find($id);
        if (!$timeException) {
            return response()->json(['code' => 1003, 'message' => 'Request not found.'], 404);
        }

        try {
            $result = app(TimeExceptionApprovalService::class)->action(
                $timeException,
                $request->user(),
                $action,
                $validated['notes'] ?? null
            );
        } catch (\RuntimeException $exception) {
            $status = str_contains($exception->getMessage(), 'already been resolved') ? 409 : 403;
            return response()->json(['code' => 1003, 'message' => $exception->getMessage()], $status);
        }

        return response()->json([
            'code' => 1000,
            'message' => $action === 'approve' ? 'Time exception approved.' : 'Time exception rejected.',
            'data' => $this->formatRequest($result),
        ]);
    }

    private function formatRequest(TimeExceptionRequest $timeException, bool $detailed = false): array
    {
        $data = [
            'id' => $timeException->id,
            'type' => $timeException->type,
            'date' => $timeException->date?->format('Y-m-d'),
            'time' => $timeException->time,
            'request_type' => $timeException->request_type,
            'reason' => $timeException->reason,
            'is_emergency' => $timeException->is_emergency,
            'emergency_proof_due_at' => $timeException->emergency_proof_due_at?->format('Y-m-d H:i:s'),
            'status' => $timeException->status,
            'current_level' => $timeException->current_level,
            'total_levels' => $timeException->total_levels,
            'submitted_at' => $timeException->submitted_at?->format('Y-m-d H:i:s'),
            'resolved_at' => $timeException->resolved_at?->format('Y-m-d H:i:s'),
            'notes' => $timeException->notes,
            'employee' => $timeException->employee ? [
                'id' => $timeException->employee->id,
                'name' => $timeException->employee->name,
                'id_number' => $timeException->employee->id_number,
                'department' => $timeException->employee->department?->name,
            ] : null,
            'active_approval' => $timeException->activeApprovalLog ? [
                'level' => $timeException->activeApprovalLog->level_number,
                'approver_type' => $timeException->activeApprovalLog->approver_type,
                'approver_role' => $timeException->activeApprovalLog->approver_role,
            ] : null,
            'resolved_by' => $timeException->resolvedBy?->name,
        ];

        if ($detailed) {
            $data['approval_logs'] = $timeException->approvalLogs->map(fn (TimeExceptionApprovalLog $log) => [
                'level' => $log->level_number,
                'status' => $log->status,
                'opened_at' => $log->opened_at?->format('Y-m-d H:i:s'),
                'closed_at' => $log->closed_at?->format('Y-m-d H:i:s'),
                'actioned_by' => $log->actionedBy?->name,
                'notes' => $log->notes,
            ])->values();
        }

        return $data;
    }

    private function noticeMinutes(array $policy): int
    {
        return match ($policy['advance_notice'] ?? '120') {
            '0' => 0,
            '60', '120', '240' => (int) $policy['advance_notice'],
            'prev' => 0,
            'custom' => (int) ($policy['custom_notice_hours'] ?? 4) * 60,
            default => 120,
        };
    }

    private function monthlyLimit(array $policy): ?int
    {
        return match ($policy['monthly_limit'] ?? '4') {
            'none' => null,
            'custom' => (int) ($policy['custom_monthly_limit'] ?? 4),
            default => (int) $policy['monthly_limit'],
        };
    }
}
