<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TimeExceptionApprovalLog extends Model
{
    protected $fillable = [
        'time_exception_request_id',
        'level_number',
        'approver_type',
        'approver_role',
        'approver_user_id',
        'approver_user_ids',
        'actioned_user_ids',
        'approver_rule',
        'status',
        'opened_at',
        'closed_at',
        'actioned_by',
        'notes',
    ];

    protected $casts = [
        'approver_user_ids' => 'array',
        'actioned_user_ids' => 'array',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function request()
    {
        return $this->belongsTo(TimeExceptionRequest::class, 'time_exception_request_id');
    }

    public function actionedBy()
    {
        return $this->belongsTo(User::class, 'actioned_by');
    }
}
