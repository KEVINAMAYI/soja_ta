<?php

use App\Models\TimeExceptionRequest;
use App\Services\TimeExceptionApprovalService;
use Illuminate\Pagination\Paginator;
use Jantinnerezo\LivewireAlert\Facades\LivewireAlert;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new class extends Component {
    use WithPagination;

    #[Url]
    public string $filter = 'pending';

    public string $search = '';
    public ?int $rejectingRequestId = null;
    public string $rejectionNote = '';
    public array $breadcrumbItems = [];

    public function boot(): void
    {
        Paginator::useBootstrapFive();
    }

    public function mount(): void
    {
        $user = auth()->user();
        $organizationId = $user->employee?->organization_id;
        $canViewAll = $user->can('view-employees') || $user->can('approve-leave-requests');
        $hasApproval = $organizationId
            && app(TimeExceptionApprovalService::class)->hasAnyPendingApprovalFor($user, $organizationId);
        abort_unless($canViewAll || $hasApproval, 403);

        $this->breadcrumbItems = [
            ['label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => '<iconify-icon icon="solar:home-2-line-duotone" class="fs-5"></iconify-icon>'],
            ['label' => 'Time Exception Requests', 'icon' => '<iconify-icon icon="mdi:clock-alert-outline" class="fs-5"></iconify-icon>'],
        ];
    }

    public function setFilter(string $filter): void
    {
        if (!in_array($filter, ['pending', 'approved', 'rejected'], true)) {
            return;
        }

        $this->filter = $filter;
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function getCountsProperty(): array
    {
        if (!$this->canViewAll()) {
            return [
                'pending' => $this->requestQuery('pending')->count(),
                'approved' => 0,
                'approved_today' => 0,
                'rejected' => 0,
            ];
        }

        $base = TimeExceptionRequest::where('organization_id', auth()->user()->employee->organization_id);

        return [
            'pending' => $base->clone()->where('status', 'pending')->count(),
            'approved' => $base->clone()->where('status', 'approved')->count(),
            'approved_today' => $base->clone()->where('status', 'approved')->whereDate('resolved_at', today())->count(),
            'rejected' => $base->clone()->where('status', 'rejected')->count(),
        ];
    }

    public function getRequestsProperty()
    {
        $query = $this->requestQuery($this->filter);

        if ($this->search !== '') {
            $query->whereHas('employee', function ($employeeQuery) {
                $employeeQuery->where('name', 'like', '%' . $this->search . '%')
                    ->orWhere('id_number', 'like', '%' . $this->search . '%');
            });
        }

        return $query->orderByDesc('submitted_at')->paginate(10);
    }

    private function canViewAll(): bool
    {
        return auth()->user()->can('view-employees')
            || auth()->user()->can('approve-leave-requests');
    }

    private function requestQuery(string $status)
    {
        $query = TimeExceptionRequest::with(['employee.department', 'activeApprovalLog', 'resolvedBy'])
            ->where('organization_id', auth()->user()->employee->organization_id);

        if (!$this->canViewAll()) {
            app(TimeExceptionApprovalService::class)->scopeApprovableRequests($query, auth()->user());
        }

        $query->where('status', $status);
        return $query;
    }

    public function approve(int $requestId): void
    {
        $this->action($requestId, 'approve');
    }

    public function beginReject(int $requestId): void
    {
        $this->rejectingRequestId = $requestId;
        $this->rejectionNote = '';
    }

    public function confirmReject(): void
    {
        $this->validate(['rejectionNote' => 'required|string|max:500']);
        $this->action((int) $this->rejectingRequestId, 'reject', $this->rejectionNote);
        $this->rejectingRequestId = null;
        $this->rejectionNote = '';
    }

    private function action(int $requestId, string $action, ?string $notes = null): void
    {
        $timeException = TimeExceptionRequest::where('organization_id', auth()->user()->employee->organization_id)
            ->with(['employee', 'activeApprovalLog'])
            ->find($requestId);

        if (!$timeException) {
            LivewireAlert::title('Error!')->text('Request not found.')->error()->toast()->position('top-end')->show();
            return;
        }

        try {
            app(TimeExceptionApprovalService::class)->action($timeException, auth()->user(), $action, $notes);
        } catch (\RuntimeException $exception) {
            LivewireAlert::title('Unable to action request')
                ->text($exception->getMessage())
                ->error()
                ->toast()
                ->position('top-end')
                ->show();
            return;
        }

        LivewireAlert::title($action === 'approve' ? 'Approved' : 'Rejected')
            ->text('The time exception request has been ' . ($action === 'approve' ? 'approved.' : 'rejected.'))
            ->success()
            ->toast()
            ->position('top-end')
            ->show();
    }
}; ?>

@push('styles')
    <style>
        .exception-filter.active {
            background: #212529;
            border-color: #212529;
            color: #fff;
        }

        .exception-table-wrap {
            overflow-x: auto;
        }

        .exception-table {
            min-width: 900px;
            margin-bottom: 0;
        }

        .exception-type {
            display: inline-block;
            padding: .25rem .65rem;
            border-radius: 999px;
            font-size: .75rem;
            font-weight: 600;
        }

        .exception-type.late {
            background: #fff3d6;
            color: #7a4e00;
        }

        .exception-type.early {
            background: #e3eeff;
            color: #1f4f9e;
        }

        .exception-reject-overlay {
            position: fixed;
            inset: 0;
            z-index: 1090;
            display: grid;
            place-items: center;
            padding: 1rem;
            background: rgba(20, 20, 22, .55);
        }
    </style>
@endpush

<div class="row">
    <div class="col-12">
        <livewire:admin.system-settings.bread-crumb title="Time Exception Requests" :items="$breadcrumbItems"/>

        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
            <h4 class="mb-0">Time Exception Requests</h4>
            <div class="btn-group" role="group" aria-label="Filter requests">
                @foreach(['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $status => $label)
                    <button type="button"
                            class="btn btn-outline-secondary exception-filter {{ $filter === $status ? 'active' : '' }}"
                            wire:click="setFilter('{{ $status }}')">
                        {{ $label }} ({{ $this->counts[$status] }})
                    </button>
                @endforeach
            </div>
        </div>

        <div class="row g-3 mb-4">
            @foreach([
                ['label' => 'Pending', 'value' => $this->counts['pending'], 'icon' => 'mdi:timer-sand', 'color' => '#d97706', 'bg' => '#fffbeb'],
                ['label' => 'Approved today', 'value' => $this->counts['approved_today'], 'icon' => 'mdi:check-circle-outline', 'color' => '#16a34a', 'bg' => '#f0fdf4'],
                ['label' => 'Rejected', 'value' => $this->counts['rejected'], 'icon' => 'mdi:close-circle-outline', 'color' => '#dc2626', 'bg' => '#fef2f2'],
            ] as $card)
                <div class="col-md-4">
                    <div class="card border shadow-none h-100">
                        <div class="card-body d-flex align-items-center gap-3">
                            <span class="rounded-circle d-flex align-items-center justify-content-center"
                                  style="width:44px;height:44px;background:{{ $card['bg'] }};color:{{ $card['color'] }}">
                                <iconify-icon icon="{{ $card['icon'] }}" class="fs-4"></iconify-icon>
                            </span>
                            <div>
                                <div class="text-muted small">{{ $card['label'] }}</div>
                                <div class="fs-4 fw-bold">{{ $card['value'] }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="card border shadow-none">
            <div class="card-header bg-white d-flex justify-content-end">
                <input type="search" class="form-control" style="max-width:320px" placeholder="Search employee"
                       wire:model.live.debounce.300ms="search" aria-label="Search employee">
            </div>
            <div class="exception-table-wrap">
                <table class="table exception-table align-middle">
                    <thead class="table-light">
                    <tr>
                        <th>Employee</th>
                        <th>Type</th>
                        <th>When</th>
                        <th>Reason</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($this->requests as $timeException)
                        <tr wire:key="time-exception-{{ $timeException->id }}">
                            <td>
                                <div class="fw-semibold">{{ $timeException->employee?->name ?? 'Unknown employee' }}</div>
                                <div class="text-muted small">
                                    {{ $timeException->employee?->department?->name ?? 'No department' }}
                                    @if($timeException->employee?->id_number)
                                        · {{ $timeException->employee->id_number }}
                                    @endif
                                </div>
                            </td>
                            <td>
                                <span class="exception-type {{ $timeException->type === 'late_arrival' ? 'late' : 'early' }}">
                                    {{ $timeException->type === 'late_arrival' ? 'Late arrival' : 'Early leave' }}
                                </span>
                                @if($timeException->request_type)
                                    <div class="small text-muted mt-1">{{ $timeException->request_type }}</div>
                                @endif
                                @if($timeException->is_emergency)
                                    <div class="small text-warning-emphasis fw-semibold mt-1">
                                        Emergency
                                        @if($timeException->emergency_proof_due_at)
                                            · Proof due {{ $timeException->emergency_proof_due_at->format('d M Y') }}
                                        @endif
                                    </div>
                                @endif
                            </td>
                            <td>{{ $timeException->date?->format('D d M Y') }}, {{ \Illuminate\Support\Str::substr($timeException->time, 0, 5) }}</td>
                            <td>{{ $timeException->reason }}</td>
                            <td>{{ $timeException->submitted_at?->format('d M Y, H:i') }}</td>
                            <td>
                                <span class="badge bg-{{ $timeException->status === 'approved' ? 'success' : ($timeException->status === 'rejected' ? 'danger' : 'warning') }}">
                                    {{ ucfirst($timeException->status) }}
                                </span>
                            </td>
                            <td>
                                @if($timeException->status === 'pending' && app(TimeExceptionApprovalService::class)->canAct($timeException, auth()->user()))
                                    <div class="d-flex gap-2">
                                        <button type="button" class="btn btn-sm btn-primary"
                                                wire:click="approve({{ $timeException->id }})">Approve</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary"
                                                wire:click="beginReject({{ $timeException->id }})">Reject</button>
                                    </div>
                                @elseif($timeException->status !== 'pending')
                                    <span class="small text-muted">
                                        @if($timeException->resolvedBy) By {{ $timeException->resolvedBy->name }} @endif
                                        @if($timeException->notes) · {{ $timeException->notes }} @endif
                                    </span>
                                @else
                                    <span class="small text-muted">Awaiting approver</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted py-5">
                                {{ $filter === 'pending' ? 'All caught up. No requests are waiting.' : 'No requests found.' }}
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @if($this->requests->hasPages())
                <div class="card-footer bg-white">{{ $this->requests->links() }}</div>
            @endif
        </div>
    </div>

    @if($rejectingRequestId)
        <div class="exception-reject-overlay" role="presentation">
            <div class="card shadow" role="dialog" aria-modal="true" aria-labelledby="reject-exception-title" style="width:440px;max-width:100%">
                <div class="card-body p-4">
                    <h5 id="reject-exception-title" class="mb-2">Reject request</h5>
                    <p class="text-muted">Add a reason that will be included in the employee notification.</p>
                    <textarea class="form-control" rows="3" wire:model="rejectionNote" aria-label="Rejection reason"></textarea>
                    @error('rejectionNote') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-outline-secondary" wire:click="$set('rejectingRequestId', null)">Cancel</button>
                        <button type="button" class="btn btn-danger" wire:click="confirmReject">Reject request</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
