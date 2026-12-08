@extends('layouts.brand')

@section('title', 'Page Not Found')
@section('description', "The page you're looking for doesn't exist.")

@section('styles')
    .nf { width: 100%; max-width: 560px; text-align: center; }
    .art { width: 168px; height: 168px; margin: 0 auto 8px; }
    .art .scan { animation: scan 3.2s ease-in-out infinite; }
    @keyframes scan { 0%, 100% { transform: translateY(0); opacity: .9; } 50% { transform: translateY(64px); opacity: .5; } }
    .code { margin: 0; font-size: clamp(64px, 14vw, 104px); line-height: 1; font-weight: 750; letter-spacing: -.04em; color: var(--brand-ink); font-variant-numeric: tabular-nums; }
    h1 { margin: 16px 0 8px; font-size: clamp(22px, 4vw, 28px); line-height: 1.25; letter-spacing: -.015em; }
    .lead { margin: 0 auto; max-width: 42ch; color: var(--muted); }
    .actions { display: flex; flex-wrap: wrap; gap: 12px; justify-content: center; margin-top: 32px; }
    .actions[hidden] { display: none; }
@endsection

@section('content')
    <div class="nf rise">
        <svg class="art" viewBox="0 0 168 168" role="img" aria-label="An empty box inside a scanner frame">
            <g fill="none" stroke="#94A3B8" stroke-width="4" stroke-linecap="round">
                <path d="M20 48V28a8 8 0 0 1 8-8h20M120 20h20a8 8 0 0 1 8 8v20M148 120v20a8 8 0 0 1-8 8h-20M48 148H28a8 8 0 0 1-8-8v-20"/>
            </g>
            <g fill="none" stroke="#0F172A" stroke-width="3.5" stroke-linejoin="round" stroke-linecap="round">
                <path d="M52 78l32-14 32 14v36l-32 14-32-14z" fill="#FFFFFF"/>
                <path d="M52 78l32 14 32-14M84 92v36"/>
                <path d="M52 78l-10-14 32-12 10 12M116 78l10-14-32-12-10 12" fill="#E0F2FE"/>
            </g>
            <rect class="scan" x="36" y="44" width="96" height="3" rx="1.5" fill="#0EA5E9"/>
        </svg>

        <p class="code" aria-hidden="true">404</p>
        <h1>Page Not Found</h1>
        <p class="lead">The page you're looking for doesn't exist, may have been moved, or is temporarily unavailable.</p>

        <div class="actions" id="actions" hidden>
            <button type="button" class="btn btn-primary" id="back">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
                Go Back
            </button>
        </div>
    </div>
@endsection

@section('scripts')
    <script>
        // "Go Back" is shown only when there is a page to return to.
        if (window.history.length > 1) {
            document.getElementById('actions').hidden = false;
            document.getElementById('back').addEventListener('click', function () { window.history.back(); });
        }
    </script>
@endsection
