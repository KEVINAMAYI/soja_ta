<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_connections', function (Blueprint $table) {
            if (! Schema::hasColumn('warehouse_connections', 'enabled')) {
                $table->boolean('enabled')->default(false);
            }
            if (! Schema::hasColumn('warehouse_connections', 'historical_completed_at')) {
                $table->dateTime('historical_completed_at')->nullable();
            }
            if (! Schema::hasColumn('warehouse_connections', 'historical_configuration_version')) {
                $table->uuid('historical_configuration_version')->nullable();
            }
        });

        Schema::create('warehouse_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('configuration_version');
            $table->string('kind', 20);
            $table->boolean('is_mock')->default(false);
            $table->string('status', 20)->default('running');
            $table->unsignedSmallInteger('batch_size');
            $table->unsignedSmallInteger('stage_index')->default(0);
            $table->json('stages');
            $table->json('progress');
            $table->json('summary');
            $table->boolean('replaying')->default(false);
            $table->date('scheduled_for')->nullable();
            $table->string('report_email', 254);
            $table->string('report_status', 20)->default('waiting');
            $table->unsignedSmallInteger('report_attempts')->default(0);
            $table->dateTime('report_available_at')->nullable();
            $table->text('report_error')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['warehouse_connection_id', 'scheduled_for'], 'warehouse_daily_run_unique');
            $table->index(['warehouse_connection_id', 'status', 'id'], 'warehouse_active_runs');
            $table->index(['report_status', 'report_available_at'], 'warehouse_pending_reports');
        });

        Schema::create('warehouse_sync_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_sync_run_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('stage_index');
            $table->string('dataset', 30);
            $table->string('operation', 20);
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('cursor_from')->default(0);
            $table->unsignedBigInteger('cursor_to')->default(0);
            $table->json('context')->nullable();
            $table->longText('payload')->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedSmallInteger('row_count')->default(0);
            $table->dateTime('available_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->index(['warehouse_sync_run_id', 'status', 'stage_index', 'id'], 'warehouse_batch_work');
        });

        Schema::create('warehouse_sync_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_sync_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('attempt_number');
            $table->string('status', 20);
            $table->text('failure_reason')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
        });

        Schema::create('warehouse_sync_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_connection_id')->constrained()->cascadeOnDelete();
            $table->string('dataset', 30);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('last_seen_run_id');
            $table->unique(['warehouse_connection_id', 'dataset', 'source_id'], 'warehouse_record_identity');
            $table->index(['warehouse_connection_id', 'dataset', 'last_seen_run_id'], 'warehouse_record_reconciliation');
        });

        Schema::create('warehouse_raw_punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id')->index();
            $table->string('device_sn', 100);
            $table->string('vendor_log_id', 100);
            $table->string('pin', 64);
            $table->dateTime('event_time');
            $table->integer('event_no')->nullable();
            $table->string('direction', 30)->nullable();
            $table->text('vendor_state')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'device_sn', 'vendor_log_id'], 'warehouse_raw_punch_identity');
            $table->index(['organization_id', 'id']);
            $table->index(['organization_id', 'pin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_raw_punches');
        Schema::dropIfExists('warehouse_sync_records');
        Schema::dropIfExists('warehouse_sync_attempts');
        Schema::dropIfExists('warehouse_sync_batches');
        Schema::dropIfExists('warehouse_sync_runs');
        Schema::table('warehouse_connections', function (Blueprint $table) {
            $table->dropColumn(['enabled', 'historical_completed_at', 'historical_configuration_version']);
        });
    }
};
