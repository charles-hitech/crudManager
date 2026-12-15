<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login &mdash; SyncCare</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">
    <link href="{{ asset('assets/css/app.css') }}" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 60%, #0f172a 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .login-card { width: 100%; max-width: 420px; border: none; border-radius: 1rem; box-shadow: 0 25px 60px rgba(0,0,0,0.45); }
        .login-logo { font-size: 2rem; font-weight: 700; letter-spacing: -0.5px; }
        .login-logo .arrow { color: #3b82f6; }
        .btn-login { background: linear-gradient(90deg, #2563eb, #1d4ed8); border: none; font-weight: 600; letter-spacing: 0.3px; }
        .btn-login:hover { background: linear-gradient(90deg, #1d4ed8, #1e40af); }
        .input-icon-wrap { position: relative; }
        .input-icon-wrap .bi { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #6b7280; font-size: 1rem; pointer-events: none; }
        .input-icon-wrap input { padding-left: 2.25rem; }
        .brand-badge {
            display: inline-block; font-size: 0.7rem; font-weight: 600; letter-spacing: 1.5px; text-transform: uppercase;
            background: rgba(59,130,246,0.15); color: #93c5fd; padding: 2px 10px; border-radius: 20px; border: 1px solid rgba(59,130,246,0.3);
        }
    </style>
</head>
<body>
    <div class="login-card card p-4 p-md-5">
        <div class="text-center mb-4">
            <div class="login-logo text-dark mb-1">SyncCare</div>
            <span class="brand-badge">Integration Suite</span>
            <p class="text-muted mt-3 mb-0" style="font-size:0.9rem;">Sign in to your account</p>
        </div>

        @if (session('login_error'))
            <div class="alert alert-danger py-2 px-3 d-flex align-items-center gap-2 mb-3">
                <i class="bi bi-exclamation-circle-fill"></i>
                <span>{{ session('login_error') }}</span>
            </div>
        @endif

        <form method="POST" action="{{ url('/login') }}" autocomplete="on">
            @csrf
            <div class="mb-3">
                <label for="email" class="form-label fw-semibold">Email address</label>
                <div class="input-icon-wrap">
                    <i class="bi bi-envelope"></i>
                    <input type="email" class="form-control" id="email" name="email" value="{{ old('email') }}" placeholder="you@example.com" required autofocus>
                </div>
            </div>
            <div class="mb-4">
                <label for="password" class="form-label fw-semibold">Password</label>
                <div class="input-icon-wrap">
                    <i class="bi bi-lock"></i>
                    <input type="password" class="form-control" id="password" name="password" placeholder="••••••••" required>
                </div>
            </div>
            <button type="submit" class="btn btn-login btn-primary w-100 py-2">
                <i class="bi bi-box-arrow-in-right me-1"></i> Sign In
            </button>
        </form>

        <p class="text-center text-muted mt-4 mb-0" style="font-size: 0.8rem;">
            &copy; {{ date('Y') }} RetailCare Australia
        </p>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
