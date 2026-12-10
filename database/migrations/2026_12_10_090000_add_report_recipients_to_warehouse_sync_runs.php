<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_sync_runs', function (Blueprint $table) {
            $table->json('report_recipients')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_sync_runs', function (Blueprint $table) {
            $table->dropColumn('report_recipients');
        });
    }
};
