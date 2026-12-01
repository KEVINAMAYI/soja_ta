<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('time_exception_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->index();
            $table->foreignId('employee_id')->index();
            $table->foreignId('department_id')->nullable()->index();
            $table->string('type');
            $table->date('date')->index();
            $table->time('time');
            $table->string('request_type')->nullable();
            $table->text('reason');
            $table->boolean('is_emergency')->default(false);
            $table->dateTime('emergency_proof_due_at')->nullable();
            $table->string('status')->default('pending')->index();
            $table->unsignedTinyInteger('current_level')->nullable();
            $table->unsignedTinyInteger('total_levels')->nullable();
            $table->dateTime('submitted_at');
            $table->dateTime('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('time_exception_approval_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('time_exception_request_id')->index();
            $table->unsignedTinyInteger('level_number');
            $table->string('approver_type');
            $table->string('approver_role')->nullable();
            $table->foreignId('approver_user_id')->nullable();
            $table->text('approver_user_ids')->nullable();
            $table->text('actioned_user_ids')->nullable();
            $table->string('approver_rule')->default('anyone_approve');
            $table->string('status')->default('pending');
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->foreignId('actioned_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('time_exception_approval_logs');
        Schema::dropIfExists('time_exception_requests');
    }
};
