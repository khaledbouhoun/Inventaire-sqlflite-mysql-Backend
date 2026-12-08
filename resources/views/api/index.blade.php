@extends('layouts.brand')

@section('title', 'API Service')
@section('description', 'Inventaire API service.')

@section('styles')
    .card { width: 100%; max-width: 640px; background: var(--card); border: 1px solid var(--line); border-radius: var(--radius); box-shadow: 0 1px 2px rgba(15,23,42,.04), 0 8px 24px rgba(15,23,42,.05); overflow: hidden; }
    .head { padding: 32px 32px 24px; border-bottom: 1px solid var(--line); }
    .eyebrow { margin: 0 0 6px; font-size: 14px; font-weight: 600; color: var(--brand-ink); }
    h1 { margin: 0; font-size: clamp(24px, 4.5vw, 30px); line-height: 1.2; letter-spacing: -.02em; }
    .lead { margin: 10px 0 0; color: var(--muted); }
    dl { margin: 0; padding: 8px 32px 16px; }
    .row { display: grid; grid-template-columns: 120px 1fr; gap: 16px; align-items: center; padding: 14px 0; border-bottom: 1px solid var(--line); }
    .row:last-child { border-bottom: 0; }
    dt { font-size: 14px; color: var(--faint); }
    dd { margin: 0; min-width: 0; }
    .pill { display: inline-flex; align-items: center; gap: 8px; padding: 4px 12px; border-radius: 999px; background: var(--ok-soft); color: var(--ok); font-size: 14px; font-weight: 600; }
    .dot { width: 8px; height: 8px; border-radius: 50%; background: currentColor; }
    .url { display: flex; align-items: center; gap: 8px; }
    code { flex: 1; min-width: 0; overflow-x: auto; white-space: nowrap; padding: 8px 12px; border-radius: 8px; background: var(--bg); border: 1px solid var(--line); font: 14px/1.5 ui-monospace, "Cascadia Mono", Consolas, Menlo, monospace; color: var(--ink); }
    .copy { min-height: 38px; padding: 0 14px; font-size: 14px; }
    .note { margin: 0; padding: 20px 32px; background: var(--bg); border-top: 1px solid var(--line); font-size: 14px; color: var(--muted); }
    @media (max-width: 520px) {
        .head { padding: 24px 20px 20px; } dl { padding: 4px 20px 8px; } .note { padding: 16px 20px; }
        .row { grid-template-columns: 1fr; gap: 6px; }
    }
@endsection

@section('content')
    <section class="card rise" aria-labelledby="title">
        <div class="head">
            <p class="eyebrow">API Service</p>
            <h1 id="title">Inventaire API</h1>
            <p class="lead">Backend API is running.</p>
        </div>

        <dl>
            <div class="row">
                <dt>Status</dt>
                <dd><span class="pill"><span class="dot" aria-hidden="true"></span>Accepting requests</span></dd>
            </div>
            <div class="row">
                <dt>Base URL</dt>
                <dd class="url">
                    <code id="base-url">{{ $baseUrl }}</code>
                    <button type="button" class="btn btn-ghost copy" id="copy" hidden>Copy</button>
                </dd>
            </div>
            <div class="row">
                <dt>Format</dt>
                <dd>JSON over HTTPS</dd>
            </div>
        </dl>

        <p class="note">This service provides API access to the Inventaire application. Requests are accepted from authorized clients only.</p>
    </section>
@endsection

@section('scripts')
    <script>
        (function () {
            var btn = document.getElementById('copy');
            if (!navigator.clipboard) return;
            btn.hidden = false;
            btn.addEventListener('click', function () {
                navigator.clipboard.writeText(document.getElementById('base-url').textContent).then(function () {
                    btn.textContent = 'Copied';
                    setTimeout(function () { btn.textContent = 'Copy'; }, 1600);
                });
            });
        })();
    </script>
@endsection
