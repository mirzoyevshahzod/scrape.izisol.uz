@extends('layouts.app')

@section('title', 'Ngrok\'ga yuborish')

@push('styles')
    <style>
        .api-status:empty {
            display: none;
        }
        .log-line-found { color: #7ee2a8; }
        .log-line-missing { color: #ff9b9b; }
        .log-line-step { color: #9cc9ff; }
        .step-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 3px 10px;
            border-radius: 999px;
            background: var(--ui-surface-2);
            font-size: 0.8125rem;
            white-space: nowrap;
        }
        .endpoint-preview {
            word-break: break-all;
        }
    </style>
@endpush

@section('content')
    <div class="page-header">
        <div>
            <h1>Ngrok'ga yuborish</h1>
            <p>Barcha chegara navbatlarini scraping qilib, natijani siz kiritgan ngrok manziliga yuborish.</p>
        </div>
    </div>

    @unless ($hasApiKey)
        <div class="alert alert-warning">
            <i class="fas fa-key me-1"></i>
            Serverning <code>.env</code> faylida <code>CHECKPOINT_SCRAPER_API_KEY</code> yo'q — so'rovlar API kalitisiz yuboriladi
            va qabul qiluvchi ularni rad etishi mumkin.
        </div>
    @endunless

    <div id="worker-warning" class="alert alert-warning d-none">
        <i class="fas fa-triangle-exclamation me-1"></i>
        Ish bir daqiqadan beri navbatda turibdi — serverda queue worker ishlamayotgan bo'lishi mumkin.
    </div>

    <div class="row g-4 mb-4">
        <div class="col-lg-7">
            <div class="card action-card h-100">
                <div class="card-body">
                    <div class="action-head">
                        <span class="icon-tile"><i class="fas fa-satellite-dish"></i></span>
                        <div>
                            <h2>Ngrok manzili</h2>
                            <p>ngrok bergan manzilni kiriting, masalan <code>https://abcd-12-34-56-78.ngrok-free.app</code>.</p>
                        </div>
                    </div>

                    <form id="start-form" class="d-flex flex-column gap-3">
                        <div>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-link"></i></span>
                                <input type="text" class="form-control" id="url-input" name="url" autocomplete="off" spellcheck="false"
                                       placeholder="https://xxxx.ngrok-free.app" value="{{ $baseUrl }}">
                                <button type="button" class="btn btn-light" id="save-btn" title="Faqat saqlash">
                                    <i class="fas fa-floppy-disk me-1"></i>Saqlash
                                </button>
                                <button type="button" class="btn btn-light" id="ping-btn" title="Manzil javob beryaptimi">
                                    <i class="fas fa-plug-circle-check me-1"></i>Tekshirish
                                </button>
                            </div>
                            <div class="small text-muted mt-2">
                                Yuboriladigan manzil:
                                <code class="endpoint-preview" id="endpoint-preview">—</code>
                            </div>
                            <div class="mt-2" id="api-status"></div>
                        </div>

                        <button type="submit" class="btn btn-primary py-2" id="start-btn">
                            <i class="fas fa-paper-plane me-1"></i>Barcha scraping'ni yuborish
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card h-100">
                <div class="card-header"><i class="fas fa-circle-info me-2 text-muted"></i>Qanday ishlaydi</div>
                <div class="card-body small">
                    <ol class="ps-3 mb-3 d-flex flex-column gap-2">
                        <li>Tugma bosilganda kiritilgan manzil saqlanadi va keyingi safar ham shu yerda turadi.</li>
                        <li>
                            Scraping'lar ketma-ket ishlaydi:
                            @foreach ($steps as $step)
                                <b>{{ $step['label'] }}</b>@if (! $loop->last), @endif
                            @endforeach.
                            Har biri topgan recordlarni darhol <code>{{ $path }}</code> manziliga yuboradi.
                        </li>
                        <li>Bittasi xato bersa ham qolganlari davom etadi; qaysi biri o'tmagani "Ishlar tarixi"da ko'rinadi.</li>
                    </ol>
                    <div class="text-muted">
                        ngrok qayta ishga tushsa, manzili o'zgaradi — yangisini shu yerga kiritib, qaytadan yuboring.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header d-flex align-items-center justify-content-between gap-2 flex-wrap">
            <span><i class="fas fa-clock me-2 text-muted"></i>Har soatda avtomatik yuborish</span>
            <span id="auto-badge"></span>
        </div>
        <div class="card-body">
            <form id="auto-form" class="row g-3 align-items-end">
                <div class="col-lg-5">
                    <label class="form-label small text-muted" for="auto-url">Manzil</label>
                    <input type="text" class="form-control" id="auto-url" autocomplete="off" spellcheck="false" value="{{ $auto['url'] }}">
                </div>
                <div class="col-lg-4">
                    <label class="form-label small text-muted" for="auto-key">API kaliti (X-API-KEY)</label>
                    <input type="password" class="form-control" id="auto-key" autocomplete="new-password" spellcheck="false">
                    <div class="form-check small mt-1 d-none" id="auto-clear-wrap">
                        <input class="form-check-input" type="checkbox" id="auto-clear">
                        <label class="form-check-label" for="auto-clear">Saqlangan kalitni o'chirish (.env'dagisi ishlatiladi)</label>
                    </div>
                </div>
                <div class="col-lg-3">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="auto-enabled" @checked($auto['enabled'])>
                        <label class="form-check-label" for="auto-enabled">Har soatda yuborish</label>
                    </div>
                </div>
                <div class="col-12 d-flex flex-wrap gap-2 align-items-center">
                    <button type="submit" class="btn btn-primary" id="auto-save-btn"><i class="fas fa-floppy-disk me-1"></i>Saqlash</button>
                    <button type="button" class="btn btn-light" id="auto-ping-btn"><i class="fas fa-plug-circle-check me-1"></i>Tekshirish</button>
                    <button type="button" class="btn btn-light" id="auto-start-btn"><i class="fas fa-paper-plane me-1"></i>Hozir yuborish</button>
                    <span id="auto-status"></span>
                </div>
            </form>
            <div class="small text-muted mt-3">
                Har soat boshida Qozoq, Belarus, Zitic va Turkiya scraping'lari <code id="auto-endpoint">{{ $auto['endpoint'] }}</code> manziliga yuboriladi.
                Belarus ma'lumoti ofis kompyuteridagi brauzerdan keladi (oxirgi 90 daqiqadagisi) — captcha yechilmagan bo'lsa, faqat Belarus o'tkazib yuboriladi.
                "Tekshirish" va "Hozir yuborish" saqlangan sozlamalar bilan ishlaydi.
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><i class="fas fa-clock-rotate-left me-2 text-muted"></i>Ishlar tarixi</div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Holat</th>
                        <th>Scraping'lar</th>
                        <th class="d-none d-lg-table-cell">Manzil</th>
                        <th class="d-none d-md-table-cell">Kim</th>
                        <th class="d-none d-sm-table-cell">Boshlangan</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="runs-body">
                    <tr><td colspan="7" class="text-center text-muted py-4">Yuklanmoqda…</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <div class="modal fade" id="output-modal" tabindex="-1">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="output-title">Natija</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div id="output-steps" class="d-flex flex-wrap gap-2 mb-3"></div>
                    <pre class="console-output mb-0" id="output-body"></pre>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const PATH = @json($path);

            let auto = @json($auto);

            const urls = {
                autoSave: @json(route('checkpoint-send.auto')),
                autoPing: @json(route('checkpoint-send.auto.ping')),
                autoStart: @json(route('checkpoint-send.auto.start')),
                save: @json(route('checkpoint-send.url')),
                start: @json(route('checkpoint-send.start')),
                ping: @json(route('checkpoint-send.ping')),
                runs: @json(route('checkpoint-send.runs')),
                run: @json(url('checkpoint-send/runs')),
            };

            const STATUS = {
                queued: ['bg-secondary-subtle text-secondary-emphasis', 'Navbatda'],
                running: ['bg-primary-subtle text-primary-emphasis', 'Ishlayapti'],
                success: ['bg-success-subtle text-success-emphasis', 'Yuborildi'],
                failed: ['bg-danger-subtle text-danger-emphasis', 'Xato'],
                stale: ['bg-warning-subtle text-warning-emphasis', 'Tiqilib qolgan'],
            };

            const STEP = {
                ok: '✅',
                failed: '❌',
                running: '⏳',
                waiting: '⌛',
                unknown: '·',
            };

            const modal = new bootstrap.Modal(document.getElementById('output-modal'));
            const urlInput = document.getElementById('url-input');
            const startBtn = document.getElementById('start-btn');
            let openRunId = null;
            let pollTimer = null;
            let running = false;

            function el(tag, className, text) {
                const node = document.createElement(tag);
                if (className) node.className = className;
                if (text !== undefined && text !== null) node.textContent = text;
                return node;
            }

            function badge(status) {
                const [cls, label] = STATUS[status] || ['bg-secondary-subtle text-secondary-emphasis', status];
                const node = el('span', 'badge ' + cls, label);
                if (status === 'running') node.prepend(el('span', 'spinner-border spinner-border-sm me-1'));
                return node;
            }

            function stepPills(steps) {
                const wrap = el('div', 'd-flex flex-wrap gap-1');
                steps.forEach(function (step) {
                    wrap.append(el('span', 'step-pill', STEP[step.state] + ' ' + step.label));
                });
                return wrap;
            }

            function duration(seconds) {
                if (seconds === null || seconds === undefined) return '';
                const m = Math.floor(seconds / 60);
                return m ? m + ' daq ' + (seconds % 60) + ' s' : seconds + ' s';
            }

            // ---------- Manzil ----------
            function preview() {
                let value = urlInput.value.trim().replace(/\/+$/, '');
                if (value && !/^https?:\/\//i.test(value)) value = 'https://' + value;
                try {
                    const parsed = new URL(value);
                    document.getElementById('endpoint-preview').textContent = parsed.origin + PATH;
                } catch (e) {
                    document.getElementById('endpoint-preview').textContent = '—';
                }
                startBtn.disabled = running || !urlInput.value.trim();
            }

            urlInput.addEventListener('input', function () {
                document.getElementById('api-status').replaceChildren();
                preview();
            });

            async function post(url) {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify({ url: urlInput.value.trim() }),
                });
                const data = await response.json().catch(function () { return {}; });

                if (!response.ok) {
                    const firstError = data.errors ? Object.values(data.errors)[0][0] : null;
                    throw new Error(firstError || data.message || 'Xatolik: HTTP ' + response.status);
                }

                if (data.url) {
                    urlInput.value = data.url;
                    preview();
                }

                return data;
            }

            document.getElementById('save-btn').addEventListener('click', async function () {
                const button = this;
                button.disabled = true;
                try {
                    uiToast((await post(urls.save)).message, 'success');
                } catch (error) {
                    uiToast(error.message, 'danger');
                } finally {
                    button.disabled = false;
                }
            });

            document.getElementById('ping-btn').addEventListener('click', async function () {
                const button = this;
                const status = document.getElementById('api-status');
                button.disabled = true;
                status.replaceChildren(el('span', 'text-muted small', 'Tekshirilmoqda…'));

                try {
                    const data = await post(urls.ping);
                    status.replaceChildren(el('span',
                        'badge text-wrap text-start ' + (data.ok ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis'),
                        (data.ok ? '✅ ' : '❌ ') + data.message + ' · ' + data.ms + ' ms'));
                } catch (error) {
                    status.replaceChildren(el('span', 'badge bg-danger-subtle text-danger-emphasis text-wrap text-start', '❌ ' + error.message));
                } finally {
                    button.disabled = false;
                }
            });

            document.getElementById('start-form').addEventListener('submit', async function (e) {
                e.preventDefault();
                if (!urlInput.value.trim()) return;
                startBtn.disabled = true;

                try {
                    const data = await post(urls.start);
                    uiToast(data.message, 'success');
                    refresh();
                    openOutput(data.run.id);
                } catch (error) {
                    uiToast(error.message, 'danger');
                    startBtn.disabled = false;
                }
            });

            // ---------- Avtomatik yuborish ----------
            function renderAuto() {
                document.getElementById('auto-badge').replaceChildren(el('span',
                    'badge ' + (auto.enabled ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis'),
                    auto.enabled ? 'Yoqilgan' : 'O\'chirilgan'));
                document.getElementById('auto-endpoint').textContent = auto.endpoint;
                document.getElementById('auto-key').value = '';
                document.getElementById('auto-key').placeholder = auto.key_hint
                    ? 'Saqlangan (' + auto.key_hint + ') — o\'zgartirish uchun yangisini kiriting'
                    : '.env\'dagi kalit ishlatiladi — boshqasi kerak bo\'lsa kiriting';
                document.getElementById('auto-clear').checked = false;
                document.getElementById('auto-clear-wrap').classList.toggle('d-none', !auto.key_hint);
            }

            async function postJson(url, payload) {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload || {}),
                });
                const data = await response.json().catch(function () { return {}; });

                if (!response.ok) {
                    const firstError = data.errors ? Object.values(data.errors)[0][0] : null;
                    throw new Error(firstError || data.message || 'Xatolik: HTTP ' + response.status);
                }

                return data;
            }

            function withButton(button, action) {
                return async function (e) {
                    if (e) e.preventDefault();
                    button.disabled = true;
                    try {
                        await action();
                    } catch (error) {
                        uiToast(error.message, 'danger');
                    } finally {
                        button.disabled = false;
                    }
                };
            }

            const autoSaveBtn = document.getElementById('auto-save-btn');
            document.getElementById('auto-form').addEventListener('submit', withButton(autoSaveBtn, async function () {
                const data = await postJson(urls.autoSave, {
                    url: document.getElementById('auto-url').value.trim(),
                    key: document.getElementById('auto-key').value.trim(),
                    clear_key: document.getElementById('auto-clear').checked,
                    enabled: document.getElementById('auto-enabled').checked,
                });
                auto = data.auto;
                document.getElementById('auto-url').value = auto.url;
                renderAuto();
                uiToast(data.message, 'success');
            }));

            const autoPingBtn = document.getElementById('auto-ping-btn');
            autoPingBtn.addEventListener('click', withButton(autoPingBtn, async function () {
                const status = document.getElementById('auto-status');
                status.replaceChildren(el('span', 'text-muted small', 'Tekshirilmoqda…'));
                try {
                    const data = await postJson(urls.autoPing);
                    status.replaceChildren(el('span',
                        'badge text-wrap text-start ' + (data.ok ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis'),
                        (data.ok ? '✅ ' : '❌ ') + data.message + ' · ' + data.ms + ' ms'));
                } catch (error) {
                    status.replaceChildren();
                    throw error;
                }
            }));

            const autoStartBtn = document.getElementById('auto-start-btn');
            autoStartBtn.addEventListener('click', withButton(autoStartBtn, async function () {
                const data = await postJson(urls.autoStart);
                uiToast(data.message, 'success');
                refresh();
                openOutput(data.run.id);
            }));

            renderAuto();

            // ---------- Ishlar tarixi ----------
            function renderRuns(runs) {
                const body = document.getElementById('runs-body');
                body.replaceChildren();

                if (!runs.length) {
                    const row = el('tr');
                    const cell = el('td', 'text-center text-muted py-4', 'Hali hech narsa yuborilmagan.');
                    cell.colSpan = 7;
                    row.append(cell);
                    body.append(row);
                    return;
                }

                runs.forEach(function (run) {
                    const row = el('tr');

                    const statusCell = el('td');
                    statusCell.append(badge(run.status));
                    if (!run.active && run.duration !== null) statusCell.append(el('div', 'small text-muted', duration(run.duration)));

                    const stepsCell = el('td');
                    if (run.auto) stepsCell.append(el('div', 'small text-muted mb-1', '⏱ Avtomatik'));
                    stepsCell.append(stepPills(run.steps));

                    const urlCell = el('td', 'd-none d-lg-table-cell');
                    const url = el('span', 'd-inline-block text-truncate align-middle small text-muted', run.url || '—');
                    url.style.maxWidth = '260px';
                    url.title = run.url || '';
                    urlCell.append(url);

                    const actions = el('td', 'text-end');
                    const resultBtn = el('button', 'btn btn-sm btn-light', 'Natija');
                    resultBtn.type = 'button';
                    resultBtn.addEventListener('click', function () { openOutput(run.id); });
                    actions.append(resultBtn);

                    row.append(
                        el('td', 'text-muted', run.id),
                        statusCell,
                        stepsCell,
                        urlCell,
                        el('td', 'd-none d-md-table-cell', run.user || (run.auto ? 'Jadval' : '—')),
                        el('td', 'text-muted small d-none d-sm-table-cell', run.started_at || run.created_at),
                        actions
                    );
                    body.append(row);
                });
            }

            async function refresh() {
                try {
                    const response = await fetch(urls.runs, { headers: { Accept: 'application/json' } });
                    if (!response.ok) return;
                    const data = await response.json();

                    renderRuns(data.runs);
                    running = data.runs.some(function (run) { return run.active; });
                    preview();
                    autoStartBtn.disabled = running;
                    document.getElementById('worker-warning').classList.toggle('d-none',
                        !data.runs.some(function (run) { return run.status === 'queued' && run.queued_seconds > 60; }));

                    schedule(running ? 3000 : 15000);
                } catch (e) {
                    schedule(15000);
                }
            }

            function schedule(ms) {
                clearTimeout(pollTimer);
                pollTimer = setTimeout(refresh, ms);
            }

            // ---------- Natija oynasi ----------
            function renderLog(text) {
                const pre = document.getElementById('output-body');
                const atBottom = pre.scrollTop + pre.clientHeight >= pre.scrollHeight - 20;
                pre.replaceChildren();

                (text || '(hali chiqish yo\'q)').split('\n').forEach(function (line) {
                    let cls = null;
                    if (line.startsWith('✔') || line.startsWith('API response')) cls = 'log-line-found';
                    else if (line.startsWith('❌') || line.startsWith('✖') || line.startsWith('Response:')) cls = 'log-line-missing';
                    else if (line.startsWith('▶')) cls = 'log-line-step';
                    pre.append(el('span', cls, line + '\n'));
                });

                if (atBottom) pre.scrollTop = pre.scrollHeight;
            }

            async function loadOutput() {
                if (openRunId === null) return;

                const response = await fetch(urls.run + '/' + openRunId, { headers: { Accept: 'application/json' } });
                if (!response.ok) return;
                const run = await response.json();

                document.getElementById('output-title').replaceChildren(
                    document.createTextNode('#' + run.id + ' → ' + (run.url || '') + ' '), badge(run.status));
                document.getElementById('output-steps').replaceChildren(stepPills(run.steps));
                renderLog(run.output);

                if (run.active) setTimeout(loadOutput, 2000);
            }

            function openOutput(id) {
                openRunId = id;
                document.getElementById('output-title').textContent = '#' + id;
                document.getElementById('output-body').textContent = 'Yuklanmoqda…';
                document.getElementById('output-steps').replaceChildren();
                modal.show();
                loadOutput();
            }

            document.getElementById('output-modal').addEventListener('hidden.bs.modal', function () { openRunId = null; });

            preview();
            refresh();
        })();
    </script>
@endpush
