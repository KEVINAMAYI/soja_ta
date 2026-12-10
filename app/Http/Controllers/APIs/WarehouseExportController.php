<?php

namespace App\Http\Controllers\APIs;

use App\Http\Controllers\Controller;
use App\Services\Warehouse\WarehouseSchema;
use App\Services\Warehouse\WarehouseSource;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use JsonException;

class WarehouseExportController extends Controller
{
    public function __invoke(Request $request, string $dataset, WarehouseSource $source): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasAnyRole(['admin', 'super-admin']) && $user->tokenCan('warehouse:read'), 403);
        $organizationId = (int) $user->employee?->organization_id;
        abort_unless($organizationId > 0, 403);
        abort_unless(isset(WarehouseSchema::TABLES[$dataset]), 404);
        $input = $request->validate(['limit' => ['sometimes', 'integer', 'between:1,500'], 'cursor' => ['sometimes', 'string', 'max:4096']]);
        $limit = (int) ($input['limit'] ?? 100);
        $after = 0;
        if (isset($input['cursor'])) {
            try {
                $cursor = json_decode(Crypt::decryptString($input['cursor']), true, flags: JSON_THROW_ON_ERROR);
            } catch (DecryptException|JsonException $exception) {
                throw ValidationException::withMessages(['cursor' => 'The warehouse cursor is invalid.']);
            }
            if (! is_array($cursor) || ($cursor['organization_id'] ?? null) !== $organizationId
                || ($cursor['dataset'] ?? null) !== $dataset || ! is_int($cursor['after'] ?? null)
                || ! is_int($cursor['upper'] ?? null) || $cursor['after'] < 0 || $cursor['upper'] < $cursor['after']) {
                throw ValidationException::withMessages(['cursor' => 'The warehouse cursor does not match this organisation, feed or range.']);
            }
            $after = $cursor['after'];
            $upper = $cursor['upper'];
        } else {
            $upper = $source->upperId($organizationId, $dataset);
        }
        $rows = $source->read($organizationId, $dataset, $after, $upper, $limit);
        $lastId = $rows === [] ? $upper : (int) end($rows)['source_id'];
        $next = count($rows) === $limit && $lastId < $upper
            ? Crypt::encryptString(json_encode([
                'organization_id' => $organizationId, 'dataset' => $dataset, 'after' => $lastId, 'upper' => $upper,
            ], JSON_THROW_ON_ERROR)) : null;

        return response()->json(['data' => $rows, 'next_cursor' => $next, 'snapshot_upper_id' => $upper, 'batch_size' => $limit])
            ->header('Cache-Control', 'no-store');
    }
}
