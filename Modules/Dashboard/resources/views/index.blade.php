@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')
<div class="row mb-4">
    <div class="col-12">
        <h2><i class="bi bi-speedometer2"></i> Dashboard</h2>
        <p class="text-muted">Overview of your workspace.</p>
    </div>
</div>

<div class="row mb-4">
    <div class="col-md-4 mb-3">
        <div class="card">
            <div class="card-body text-center">
                <i class="bi bi-people display-4 text-primary"></i>
                <h5 class="card-title mt-2">Users</h5>
                <span class="display-6">{{ $stats['users'] ?? 0 }}</span>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-3">
        <div class="card">
            <div class="card-body text-center">
                <i class="bi bi-building display-4 text-primary"></i>
                <h5 class="card-title mt-2">Companies</h5>
                <span class="display-6">{{ $stats['companies'] ?? 0 }}</span>
            </div>
        </div>
    </div>
    <div class="col-md-4 mb-3">
        <div class="card">
            <div class="card-body text-center">
                <i class="bi bi-lightning display-4 text-success"></i>
                <h5 class="card-title mt-2">Activity today</h5>
                <span class="display-6">{{ $stats['activityToday'] ?? 0 }}</span>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><i class="bi bi-journal-text"></i> Recent Activity</div>
    <div class="card-body">
        @if (empty($recentLogs) || count($recentLogs) === 0)
            <p class="text-muted">No activity logged yet.</p>
        @else
            <table class="table table-sm">
                <thead><tr><th>Time</th><th>Level</th><th>Category</th><th>Message</th></tr></thead>
                <tbody>
                    @foreach ($recentLogs as $log)
                        <tr>
                            <td><small>{{ $log->created_at }}</small></td>
                            <td>{{ $log->level }}</td>
                            <td>{{ $log->category }}</td>
                            <td><small>{{ \Illuminate\Support\Str::limit($log->message, 80) }}</small></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
@endsection
