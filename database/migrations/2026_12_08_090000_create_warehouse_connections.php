<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained()->cascadeOnDelete();
            $table->uuid('configuration_version');
            $table->string('driver', 20);
            $table->string('host', 45);
            $table->unsignedSmallInteger('port');
            $table->string('database', 64);
            $table->string('username', 64);
            $table->text('password');
            $table->string('schema_name', 64);
            $table->string('tls_server_name', 253)->nullable();
            $table->json('source_ips');
            $table->boolean('vpn_confirmed')->default(false);
            $table->json('settings');
            $table->timestamps();
        });

        Schema::create('warehouse_preflight_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('configuration_version');
            $table->boolean('is_mock');
            $table->string('status', 20);
            $table->json('checks');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['warehouse_connection_id', 'configuration_version', 'id'], 'warehouse_preflight_current');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_preflight_runs');
        Schema::dropIfExists('warehouse_connections');
    }
};
