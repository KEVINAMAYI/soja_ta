<p>SOJA-TA warehouse {{ $run->kind }} run #{{ $run->id }} finished with status: <strong>{{ $run->status }}</strong>.</p>
@if ($run->is_mock)<p><strong>Local MySQL mock only. Not a SQL Server, VPN or TLS certification.</strong></p>@endif
<p>The attached PDF contains saved feed totals and recent retry failure reasons. Full batch and attempt history is available in Account Settings &gt; Integrations.</p>
@if ($run->status !== 'succeeded')
    <p>Some batches remain unresolved. Historical loading is not considered complete while historical failures remain.</p>
@endif
