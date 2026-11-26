<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TimeExceptionRequest extends Model
{
    protected $fillable = [
        'organization_id',
        'employee_id',
        'department_id',
        'type',
        'date',
        'time',
        'request_type',
        'reason',
        'is_emergency',
        'emergency_proof_due_at',
        'status',
        'current_level',
        'total_levels',
        'submitted_at',
        'resolved_at',
        'resolved_by',
        'notes',
    ];

    protected $casts = [
        'date' => 'date',
        'is_emergency' => 'boolean',
        'emergency_proof_due_at' => 'datetime',
        'current_level' => 'integer',
        'total_levels' => 'integer',
        'submitted_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function approvalLogs()
    {
        return $this->hasMany(TimeExceptionApprovalLog::class)->orderBy('level_number');
    }

    public function activeApprovalLog()
    {
        return $this->hasOne(TimeExceptionApprovalLog::class)->where('status', 'pending');
    }

    public function resolvedBy()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
