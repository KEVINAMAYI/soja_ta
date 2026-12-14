<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Warehouse run #{{ $run->id }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #172033; }
        table { border-collapse: collapse; width: 100%; margin: 14px 0; }
        th, td { padding: 6px; border: 1px solid #d5dae2; text-align: left; }
        th { background: #edf0f5; }
        small { color: #4b5563; }
    </style>
</head>
<body>
    <h1>SOJA-TA warehouse {{ $run->kind }} summary</h1>
    @if ($run->is_mock)<p><strong>LOCAL MYSQL MOCK ONLY - NOT SQL Server / VPN / TLS certification.</strong></p>@endif
    <p>Run #{{ $run->id }} | Organisation #{{ $organizationId }} | Status: {{ $run->status }} | Unresolved batches: {{ $failedBatches }}</p>
    <p>Started: {{ $run->started_at->timezone('Africa/Nairobi')->format('Y-m-d H:i:s') }} EAT |
       Finished: {{ $run->finished_at?->timezone('Africa/Nairobi')->format('Y-m-d H:i:s') }} EAT |
       Batch limit: {{ $run->batch_size }}</p>
    <table>
        <thead><tr><th>Feed</th><th>Acknowledged rows</th><th>Inserted/updated</th><th>Unchanged</th><th>Removals acknowledged</th>@if (isset($summary['raw_import']))<th>Raw punches imported</th><th>Unmapped device events</th>@endif</tr></thead>
        <tbody>
        @foreach ($summary as $dataset => $totals)
            <tr>
                <td>{{ $dataset }}</td>
                @foreach (isset($summary['raw_import']) ? ['acknowledged', 'written', 'unchanged', 'deleted', 'raw_imported', 'raw_unmapped'] : ['acknowledged', 'written', 'unchanged', 'deleted'] as $counter)
                    <td>{{ $totals[$counter] ?? 0 }}</td>
                @endforeach
            </tr>
        @endforeach
        </tbody>
    </table>
    <small>Totals come from persisted batch acknowledgements, not full attendance recounts. An interrupted commit replay may be counted as unchanged. Timesheets are exported as recorded, without an approval claim. @if (in_array('raw_import', $run->stages, true)) This run used the legacy raw device import. @else Punches are derived from saved attendance check-in and check-out times, not raw device events. @endif</small>
    <h2>Latest failure attempts (up to 20)</h2>
    <table>
        <thead><tr><th>Batch</th><th>Feed / operation</th><th>Attempt</th><th>Reason</th></tr></thead>
        <tbody>
        @forelse ($failures as $failure)
            <tr><td>{{ $failure->batch_id }}</td><td>{{ $failure->dataset }} / {{ $failure->operation }}</td><td>{{ $failure->attempt_number }}</td><td>{{ $failure->failure_reason }}</td></tr>
        @empty
            <tr><td colspan="4">No failed attempts recorded.</td></tr>
        @endforelse
        </tbody>
    </table>
    <p>Full attempt history and exact failed cursor ranges are retained in integration monitoring. A partial historical run cannot enable daily sync. Mock runs do not certify SQL Server, VPN or TLS.</p>
</body>
</html>
