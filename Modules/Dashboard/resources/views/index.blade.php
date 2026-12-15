@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <h2><i class="bi bi-speedometer2"></i> Dashboard</h2>
        <p class="text-muted">Overview of your ERPLY integration status.</p>
    </div>
</div>

<div class="row mb-4">
    <div class="col-md-4 mb-3">
        <div class="card border-{{ $erplyConnected ? 'success' : 'danger' }}">
            <div class="card-body text-center">
                <i class="bi bi-shop{{ $erplyConnected ? '' : '-window' }} display-4 text-{{ $erplyConnected ? 'success' : 'danger' }}"></i>
                <h5 class="card-title mt-2">ERPLY Connection</h5>
                <p class="card-text">
                    @if ($erplyConnected)
                        <span class="badge bg-success">Connected</span><br>
                        <small class="text-muted">{{ $erplyCompany }}</small>
                    @else
                        <span class="badge bg-danger">Not Configured</span><br>
                        <a href="{{ url('/settings') }}" class="btn btn-sm btn-primary mt-2">Configure</a>
                    @endif
                </p>
            </div>
        </div>
    </div>

    <div class="col-md-4 mb-3">
        <div class="card">
            <div class="card-body text-center">
                <i class="bi bi-lightning display-4 text-warning"></i>
                <h5 class="card-title mt-2">Quick Actions</h5>
                <div class="d-grid gap-2">
                    <a href="{{ url('/logs') }}" class="btn btn-sm btn-outline-secondary">View Logs</a>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row mb-4">
    <div class="col-md-4 mb-3">
        <div class="card">
            <div class="card-body text-center">
                <i class="bi bi-arrow-repeat display-4 text-primary"></i>
                <h5 class="card-title mt-2">Today's Syncs</h5>
                <p class="card-text">
                    <span class="display-6">{{ (int) ($todayStats->total ?? 0) }}</span><br>
                    <small class="text-success">{{ (int) ($todayStats->success ?? 0) }} success</small> |
                    <small class="text-danger">{{ (int) ($todayStats->failed ?? 0) }} failed</small>
                </p>
            </div>
        </div>
    </div>

    <div class="col-md-4 mb-3">
        <div class="card">
            <div class="card-body text-center">
                <i class="bi bi-people display-4 text-success"></i>
                <h5 class="card-title mt-2">Customer Mappings</h5>
                <p class="card-text">
                    <span class="display-6">{{ $customerMappingCount }}</span><br>
                    <small class="text-muted">ERPLY customers linked</small>
                </p>
            </div>
        </div>
    </div>
</div>

<div class="row mb-4">
    <div class="col-12">
        <div class="card">
            <div class="card-header fw-semibold"><i class="bi bi-boxes"></i> Inventory Adjustments</div>
            <div class="card-body">
                <div class="row text-center">
                    <div class="col-4">
                        <span class="display-6 text-warning">{{ $invStats['pending'] }}</span><br>
                        <small class="text-muted">Pending</small>
                    </div>
                    <div class="col-4">
                        <span class="display-6 text-success">{{ $invStats['synced'] }}</span><br>
                        <small class="text-muted">Synced</small>
                    </div>
                    <div class="col-4">
                        <span class="display-6 text-danger">{{ $invStats['failed'] }}</span><br>
                        <small class="text-muted">Failed</small>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-5 mb-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-clock-history"></i> Last Sync Times</div>
            <div class="card-body">
                @if ($syncStates->isEmpty())
                    <p class="text-muted">No sync data yet.</p>
                @else
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Type</th><th>Direction</th><th>Last Run</th><th>Records</th></tr></thead>
                        <tbody>
                        @foreach ($syncStates as $state)
                            <tr>
                                <td>{{ ucfirst($state->entity_type) }}</td>
                                <td><small>{{ str_replace('_', ' → ', $state->direction) }}</small></td>
                                <td><small>{!! $state->last_sync_at ? e($state->last_sync_at) : '<span class="text-muted">Never</span>' !!}</small></td>
                                <td>{{ (int) $state->records_synced }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </div>
    </div>

    <div class="col-md-7 mb-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-journal-text"></i> Recent Activity</div>
            <div class="card-body" style="max-height: 400px; overflow-y: auto;">
                @if ($recentLogs->isEmpty())
                    <p class="text-muted">No activity logged yet.</p>
                @else
                    <table class="table table-sm table-striped mb-0">
                        <thead><tr><th>Time</th><th>Level</th><th>Category</th><th>Message</th></tr></thead>
                        <tbody>
                        @foreach ($recentLogs as $log)
                            @php
                                $badgeClass = match ($log->level) {
                                    'error' => 'bg-danger',
                                    'warning' => 'bg-warning text-dark',
                                    'info' => 'bg-info text-dark',
                                    default => 'bg-secondary',
                                };
                            @endphp
                            <tr>
                                <td><small>{{ $log->created_at }}</small></td>
                                <td><span class="badge {{ $badgeClass }}">{{ $log->level }}</span></td>
                                <td><small>{{ $log->category }}</small></td>
                                <td><small>{{ \Illuminate\Support\Str::limit($log->message, 80) }}</small></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
