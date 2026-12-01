<?php

use App\Models\Department;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\Shift;
use App\Models\TimeExceptionApprovalLog;
use App\Models\TimeExceptionRequest;
use App\Models\User;
use App\Notifications\TimeExceptionNotification;
use App\Services\LeaveApprovalSettings;
use App\Services\TimeExceptionApprovalService;
use App\Services\TimeExceptionPolicy;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Notification::fake();

    $this->organization = Organization::create([
        'name' => 'Time Exception Test Organization',
        'email' => 'time-exceptions@example.com',
        'phone_number' => '0700000000',
    ]);

    $this->department = Department::create([
        'organization_id' => $this->organization->id,
        'name' => 'Operations',
    ]);

    $this->shift = Shift::create([
        'organization_id' => $this->organization->id,
        'name' => 'Day shift',
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
    ]);

    $this->employeeUser = User::create([
        'name' => 'Amina Employee',
        'email' => 'amina@example.com',
        'password' => 'password',
    ]);
    $this->employee = Employee::create([
        'organization_id' => $this->organization->id,
        'department_id' => $this->department->id,
        'shift_id' => $this->shift->id,
        'user_id' => $this->employeeUser->id,
        'name' => 'Amina Employee',
        'email' => 'amina@example.com',
    ]);

    $this->approverUser = User::create([
        'name' => 'Brian Manager',
        'email' => 'brian@example.com',
        'password' => 'password',
    ]);
    Employee::create([
        'organization_id' => $this->organization->id,
        'department_id' => $this->department->id,
        'shift_id' => $this->shift->id,
        'user_id' => $this->approverUser->id,
        'name' => 'Brian Manager',
        'email' => 'brian@example.com',
    ]);

    $approval = LeaveApprovalSettings::defaults();
    $approval['enabled'] = true;
    $approval['levels'][0] = array_replace($approval['levels'][0], [
        'enabled' => true,
        'approver_type' => 'user',
        'approver_user_id' => $this->approverUser->id,
        'approver_user_ids' => [$this->approverUser->id],
    ]);
    LeaveApprovalSettings::save($this->organization->id, $approval);
});

test('employee can submit and view a request that follows the configured leave approver chain', function () {
    $requestDate = now()->addDays(2)->setTime(17, 0);
    Sanctum::actingAs($this->employeeUser);

    $response = $this->postJson('/api/time-exceptions/request', [
        'type' => 'early_leave',
        'date' => $requestDate->format('Y-m-d'),
        'time' => '15:00',
        'request_type' => 'Personal errand',
        'reason' => 'Family appointment',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.employee.name', 'Amina Employee');

    $requestId = $response->json('data.id');
    $this->assertDatabaseHas('time_exception_requests', [
        'id' => $requestId,
        'employee_id' => $this->employee->id,
        'organization_id' => $this->organization->id,
        'type' => 'early_leave',
        'status' => 'pending',
    ]);

    Notification::assertSentOnDemand(
        TimeExceptionNotification::class,
        fn ($notification, $channels, $notifiable) => $notification->event === 'requested'
            && $notifiable->routeNotificationFor('mail') === 'brian@example.com'
    );
    Notification::assertSentOnDemand(
        TimeExceptionNotification::class,
        fn ($notification, $channels, $notifiable) => $notification->event === 'submitted'
            && $notification->recipientRole === 'employee'
            && $notifiable->routeNotificationFor('mail') === 'amina@example.com'
    );

    $this->getJson('/api/time-exceptions/my-requests')
        ->assertOk()
        ->assertJsonPath('data.0.id', $requestId);

    Sanctum::actingAs($this->approverUser);
    $this->postJson("/api/time-exceptions/{$requestId}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $this->assertDatabaseHas('time_exception_approval_logs', [
        'time_exception_request_id' => $requestId,
        'status' => 'approved',
        'actioned_by' => $this->approverUser->id,
    ]);

    Notification::assertSentOnDemand(
        TimeExceptionNotification::class,
        fn ($notification, $channels, $notifiable) => $notification->event === 'approved'
            && $notifiable->routeNotificationFor('mail') === 'amina@example.com'
    );
    Notification::assertSentOnDemand(
        TimeExceptionNotification::class,
        fn ($notification, $channels, $notifiable) => $notification->event === 'decision_recorded'
            && $notification->recipientRole === 'approver'
            && $notifiable->routeNotificationFor('mail') === 'brian@example.com'
    );
});

test('employee can retrieve configured time exception request types', function () {
    Sanctum::actingAs($this->employeeUser);

    $this->getJson('/api/time-exceptions/request-types')
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Medical emergency')
        ->assertJsonPath('data.0.emergency', true)
        ->assertJsonPath('data.2.name', 'Personal errand')
        ->assertJsonPath('data.2.emergency', false);
});

test('pending approvals match individual users without database JSON functions', function () {
    $otherApprover = User::create([
        'name' => 'Other Approver',
        'email' => 'other-approver@example.com',
        'password' => 'password',
    ]);

    $createRequest = function (array $logAttributes) use ($otherApprover) {
        $request = TimeExceptionRequest::create([
            'organization_id' => $this->organization->id,
            'employee_id' => $this->employee->id,
            'type' => 'late_arrival',
            'date' => now()->addDay()->toDateString(),
            'time' => '10:00',
            'reason' => 'Appointment',
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
        TimeExceptionApprovalLog::create(array_replace([
            'time_exception_request_id' => $request->id,
            'level_number' => 1,
            'approver_type' => 'user',
            'approver_user_id' => $otherApprover->id,
            'approver_user_ids' => [$otherApprover->id, $this->approverUser->id],
            'actioned_user_ids' => [],
            'approver_rule' => 'all_approve',
            'status' => 'pending',
        ], $logAttributes));

        return $request;
    };

    $eligible = $createRequest([]);
    $alreadyActioned = $createRequest(['actioned_user_ids' => [$this->approverUser->id]]);
    $unrelated = $createRequest(['approver_user_ids' => [$otherApprover->id]]);
    $direct = $createRequest([
        'approver_user_id' => $this->approverUser->id,
        'approver_user_ids' => null,
        'actioned_user_ids' => null,
    ]);

    $service = app(TimeExceptionApprovalService::class);
    $query = TimeExceptionRequest::where('organization_id', $this->organization->id);
    $ids = $service->scopeApprovableRequests($query, $this->approverUser)->pluck('id')->all();

    expect($ids)->toContain($eligible->id, $direct->id)
        ->not->toContain($alreadyActioned->id, $unrelated->id)
        ->and($service->hasAnyPendingApprovalFor($this->approverUser, $this->organization->id))->toBeTrue();

    Sanctum::actingAs($this->approverUser);
    $this->getJson('/api/time-exceptions?per_page=1')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.last_page', 2);
});

test('time exception emails distinguish request types and keep employee QR codes private', function () {
    $this->employee->update(['qr_code' => 'EMP42']);
    $request = TimeExceptionRequest::create([
        'organization_id' => $this->organization->id,
        'employee_id' => $this->employee->id,
        'department_id' => $this->department->id,
        'type' => 'late_arrival',
        'date' => now()->addDay()->toDateString(),
        'time' => '10:00',
        'reason' => 'Medical appointment',
        'status' => 'pending',
        'submitted_at' => now(),
    ])->load('employee.organization');

    $employeeNotification = (new TimeExceptionNotification($request, 'submitted'))
        ->toMail(Notification::route('mail', 'amina@example.com'));
    expect($employeeNotification->viewData['qrCodePng'])->toBeString();

    $employeeMail = $employeeNotification->render();
    $approverMail = (new TimeExceptionNotification($request, 'requested', null, 'approver'))
        ->toMail(Notification::route('mail', 'brian@example.com'))
        ->render();

    expect($employeeMail)
        ->toContain('Late arrival')
        ->toContain('Expected arrival time')
        ->toContain('src="data:image/png;base64,')
        ->toContain('alt="Employee attendance QR code"')
        ->and($approverMail)
        ->toContain('Expected arrival time')
        ->not->toContain('Employee attendance QR code');

    $request->update(['type' => 'early_leave']);
    $earlyDepartureMail = (new TimeExceptionNotification($request->fresh('employee.organization'), 'submitted'))
        ->toMail(Notification::route('mail', 'amina@example.com'))
        ->render();

    expect($earlyDepartureMail)
        ->toContain('Early departure')
        ->toContain('Requested departure time');
});

test('monthly policy limit prevents additional requests', function () {
    $policy = TimeExceptionPolicy::get($this->organization->id);
    $policy['monthly_limit'] = '2';
    TimeExceptionPolicy::save($this->organization->id, $policy);
    Sanctum::actingAs($this->employeeUser);

    $requestDate = now()->addDays(2)->format('Y-m-d');
    $payload = [
        'type' => 'late_arrival',
        'date' => $requestDate,
        'time' => '10:00',
        'reason' => 'Appointment',
    ];

    $this->postJson('/api/time-exceptions/request', $payload)->assertCreated();
    $this->postJson('/api/time-exceptions/request', $payload)->assertCreated();
    $this->postJson('/api/time-exceptions/request', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'You have reached the monthly time exception request limit.');

    expect(TimeExceptionRequest::where('employee_id', $this->employee->id)->count())->toBe(2);
});

test('emergency request types use the filing window and proof deadline policy', function () {
    $policy = TimeExceptionPolicy::get($this->organization->id);
    $policy['monthly_limit'] = '2';
    TimeExceptionPolicy::save($this->organization->id, $policy);
    Sanctum::actingAs($this->employeeUser);

    $regularRequest = [
        'type' => 'late_arrival',
        'date' => now()->addDays(2)->format('Y-m-d'),
        'time' => '10:00',
        'request_type' => 'Personal errand',
        'reason' => 'Appointment',
    ];

    $this->postJson('/api/time-exceptions/request', $regularRequest)->assertCreated();
    $this->postJson('/api/time-exceptions/request', $regularRequest)->assertCreated();

    $eventTime = now()->subHours(6);
    $response = $this->postJson('/api/time-exceptions/request', [
        'type' => 'early_leave',
        'date' => $eventTime->format('Y-m-d'),
        'time' => $eventTime->format('H:i'),
        'request_type' => 'Medical emergency',
        'reason' => 'Urgent medical issue',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.is_emergency', true)
        ->assertJsonPath('data.status', 'pending');
    expect($response->json('data.emergency_proof_due_at'))->not->toBeNull();
    expect(TimeExceptionRequest::where('employee_id', $this->employee->id)->count())->toBe(3);
});
