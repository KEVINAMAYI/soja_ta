<?php

use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;


Volt::route('/', 'admin.dashboard.index')->middleware(['auth', 'verified']);

// Group all admin routes under the 'admin' prefix
Route::middleware(['auth'])->prefix('admin')->group(function () {

    Volt::route('dashboard', 'admin.dashboard.index')->name('dashboard');

    // Route to manage employees
    Volt::route('employees/view/{employeeId}', 'admin.employees.view')->name('employees.view');
    Volt::route('employees', 'admin.employees.index')->name('employees.index');

    //Routes to manage Settings
    Volt::route('system-settings', 'admin.system-settings.index')->name('system-settings.index');
    Volt::route('account-settings', 'admin.account-settings.index')->name('account-settings.index');

    // Route to manage Organizations
    Volt::route('organizations', 'admin.organizations.index')->name('organizations.index');

    // Route to manage Shifts
    Volt::route('shifts', 'admin.shifts.index')->name('shifts.index');
    Volt::route('shifts/view/{shift}', 'admin.shifts.view')->name('shifts.view');

    // Route to manage Employee Types
    Volt::route('employee-types', 'admin.employee-types.index')->name('employee-types.index');

    //Routes to manage Attendance
    Volt::route('timesheets', 'admin.attendance.timesheets')->name('timesheets.index');
    Volt::route('attendance', 'admin.attendance.index')->name('attendance.index');
    Volt::route('attendance/employee/{employeeId}', 'admin.attendance.employee-detailed-attendance')->name('attendance.employee-detailed-attendance');

    //Routes to manage Overtime
    Volt::route('overtime', 'admin.overtime.index')->name('overtime.index');

    //Routes to manage Reports
    Volt::route('reports/detailed', 'admin.reports.employees')->name('reports.detailed');
    Volt::route('reports/summary', 'admin.reports.summary')->name('reports.summary');
    Volt::route('reports/school-summary', 'admin.reports.school-summary')->name('reports.school-summary');
    Volt::route('reports/scheduled', 'admin.reports.schedule')->name('reports.scheduled');
    Volt::route('reports/organization', 'admin.reports.organization')->name('analytics');

    //Work Locations
    Volt::route('work-locations/view/{workLocation}', 'admin.location-assignment.view')->name('work-location.view');

    //Leaves Locations
    Volt::route('leaves', 'admin.leaves.index')->name('leaves.index');
    Volt::route('leaves/create', 'admin.leaves.create')->name('leaves.create');
    Volt::route('leave-balances', 'admin.leave-balances.index')->name('leave-balances.index');

    //shifts
    Volt::route('shifts/create', 'admin.shifts.create')->name('shifts.create');
    Volt::route('shifts/coverage', 'admin.shifts.coverage')->name('shifts.coverage');

    Volt::route('boarding', 'admin.school.boarding.index')->name('boarding.index');
    Volt::route('special-activities', 'admin.special-activities.index')->name('special-activities.index');

    //checkin-requests
    Volt::route('/checkin-requests', 'admin.checkin-requests.index')->name('checkin-requests.index');
    Volt::route('/time-exception-requests', 'admin.time-exception-requests.index')->name('time-exception-requests.index');

});

