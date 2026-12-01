<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('failed_elevate_webhooks', function (Blueprint $table) {
            $table->longText('elevate_request_data')->nullable();
        });

        DB::table('failed_elevate_webhooks')->whereNotNull('metadata')->orderBy('id')
            ->chunkById(500, function ($failures) {
                foreach ($failures as $failure) {
                    $metadata = json_decode($failure->metadata, true, 512, JSON_THROW_ON_ERROR);
                    if (isset($metadata['payload']) && is_string($metadata['payload'])) {
                        $body = $metadata['payload'];
                    } elseif (isset($metadata['payload_base64']) && is_string($metadata['payload_base64'])) {
                        $body = $metadata['payload_base64'];
                        $metadata['elevate_request_data_encoding'] = 'base64';
                    } else {
                        continue;
                    }

                    DB::table('failed_elevate_webhooks')->where('id', $failure->id)->update([
                        'elevate_request_data' => $body,
                        'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('failed_elevate_webhooks', function (Blueprint $table) {
            $table->dropColumn('elevate_request_data');
        });
    }
};
