@extends('layouts.app')

@section('title', 'Kompaniya tekshiruvi')

@push('styles')
    <style>
        .run-progress {
            height: 6px;
            min-width: 120px;
        }
        .api-status:empty {
            display: none;
        }
        .log-line-found { color: #7ee2a8; }
        .log-line-missing { color: #ff9b9b; }
        .log-line-error { color: #ffd479; }
        .log-line-pending { color: #9cc9ff; }
        .stat-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 999px;
            background: var(--ui-surface-2);
            font-size: 0.8125rem;
        }
    </style>
@endpush

@section('content')
    <div class="page-header">
        <div>
            <h1>Kompaniya tekshiruvi</h1>
            <p>Excel'dagi mashinalar kompaniyasini Mintrans'dagi amaldagi litsenziya bilan solishtirish.</p>
        </div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <span id="api-status" class="api-status"></span>
            <button type="button" class="btn btn-light" id="ping-btn">
                <i class="fas fa-plug-circle-check me-1"></i>Mintrans API'ni tekshirish
            </button>
        </div>
    </div>

    <div id="worker-warning" class="alert alert-warning d-none">
        <i class="fas fa-triangle-exclamation me-1"></i>
        Ish bir daqiqadan beri navbatda turibdi — serverda queue worker ishlamayotgan bo'lishi mumkin.
    </div>

    <div class="row g-4 mb-4">
        <div class="col-lg-7">
            <div class="card action-card h-100">
                <div class="card-body">
                    <div class="action-head">
                        <span class="icon-tile"><i class="fas fa-file-arrow-up"></i></span>
                        <div>
                            <h2>Excel yuklash</h2>
                            <p>1-qatorda <b>Гос номер</b>, <b>Организация</b> va <b>ИНН</b> sarlavhali ustunlar bo'lgan fayl (masalan autos.xlsx).</p>
                        </div>
                    </div>

                    <form id="start-form" class="d-flex flex-column gap-3">
                        <label class="dropzone" for="file-input" id="dropzone">
                            <i class="fas fa-cloud-arrow-up"></i>
                            <span class="dropzone-file" id="file-name">Excel faylni tanlang yoki shu yerga tashlang</span>
                            <span class="small">.xlsx, .xls, .csv · {{ $maxUploadMb + 0 }} MB gacha</span>
                        </label>
                        <input type="file" id="file-input" name="file" accept=".xlsx,.xls,.csv" class="d-none">

                        <button type="submit" class="btn btn-primary py-2" id="start-btn" disabled>
                            <i class="fas fa-play me-1"></i>Tekshirishni boshlash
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
                        <li>
                            Har bir O'zbekiston avtoraqami Mintrans'dan so'raladi (0.3 s oraliq bilan). Faqat <b>amaldagi</b> litsenziyalar olinadi:
                            holati "Действующий", ustidan chizilmagan, muddati o'tmagan. Kompaniya nomi Excel'dagi bilan solishtiriladi
                            (<code>ООО</code>/<code>МЧЖ</code> kabi shakllar va qo'shtirnoqlarsiz).
                        </li>
                        <li>
                            Nomi mos kelmaganlar uchun Mintrans'dagi kompaniyaning INN'i orginfo.uz'dan olinadi va Excel'dagi INN bilan
                            solishtiriladi. INN bir xil bo'lsa — kompaniya o'sha.
                        </li>
                        <li>
                            Natija Excel: <b>1-varaq</b> — kompaniyasi farq qilgan raqamlar, auto_import_template formatida (N: инн);
                            <b>"Topilmadi" varag'i</b> — Mintrans'da topilmagan yoki amaldagi litsenziyasi yo'q raqamlar.
                        </li>
                    </ol>
                    <div class="text-muted">
                        Excel'da kompaniya ko'rsatilmagan ("-" yoki bo'sh) raqamlar farq qilgan deb hisoblanadi.
                        Mintrans Avtoraqam sahifasining bazasi ishlatilmaydi — har bir raqam har safar yangidan so'raladi.
                    </div>
                </div>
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
                        <th>Fayl</th>
                        <th>Holat</th>
                        <th>Jarayon</th>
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
                    <div id="output-stats" class="d-flex flex-column gap-2 mb-3"></div>
                    <div class="progress run-progress mb-3"><div class="progress-bar" id="output-bar" style="width: 0%"></div></div>
                    <pre class="console-output mb-0" id="output-body"></pre>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            // serverning haqiqiy yuklash chegarasi (PHP upload_max_filesize / post_max_size hisobga olingan)
            const MAX_UPLOAD_MB = @json($maxUploadMb);

            const urls = {
                start: @json(route('company-check.start')),
                runs: @json(route('company-check.runs')),
                run: @json(url('company-check/runs')),
                ping: @json(route('company-check.ping')),
            };

            const STATUS = {
                queued: ['bg-secondary-subtle text-secondary-emphasis', 'Navbatda'],
                running: ['bg-primary-subtle text-primary-emphasis', 'Ishlayapti'],
                success: ['bg-success-subtle text-success-emphasis', 'Tayyor'],
                failed: ['bg-danger-subtle text-danger-emphasis', 'Xato'],
                stale: ['bg-warning-subtle text-warning-emphasis', 'Tiqilib qolgan'],
            };

            const modal = new bootstrap.Modal(document.getElementById('output-modal'));
            let openRunId = null;
            let pollTimer = null;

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

            function percent(progress) {
                if (!progress || !progress.total) return 0;
                return Math.round(progress.done / progress.total * 100);
            }

            function pills(items) {
                const wrap = el('div', 'd-flex flex-wrap gap-2');
                items.forEach(function ([label, value]) {
                    const pill = el('span', 'stat-pill');
                    pill.append(el('span', 'text-muted', label + ':'), el('b', null, value));
                    wrap.append(pill);
                });
                return wrap;
            }

            function countPills(run) {
                const c = run.counts;
                const items = [];
                if (run.progress) items.push(['Raqamlar', run.progress.done + ' / ' + run.progress.total]);
                items.push(['✅ Kompaniya mos', c.same]);
                if (c.same_inn) items.push(['shundan INN bo\'yicha', c.same_inn]);
                items.push(['🔁 Farq qildi', c.different]);
                if (c.pending) items.push(['🔎 INN kutilmoqda', c.pending]);
                items.push(['❌ Topilmadi', c.not_found], ['⛔ Amaldagi litsenziya yo\'q', c.no_active]);
                if (c.errors) items.push(['⚠️ Xatolik', c.errors]);
                if (run.progress && run.progress.dropped) items.push(['O\'zbek raqami emas', run.progress.dropped]);
                return pills(items);
            }

            function innPills(inn) {
                if (!inn) return pills([]);
                return pills([
                    ['INN: nomlar', inn.done + ' / ' + inn.total],
                    ['✅ INN topildi', inn.found],
                    ['❌ topilmadi', inn.not_found],
                ].concat(inn.errors ? [['⚠️ Xatolik', inn.errors]] : []));
            }

            // ---------- API tekshiruvi ----------
            document.getElementById('ping-btn').addEventListener('click', async function () {
                const button = this;
                const status = document.getElementById('api-status');
                button.disabled = true;
                status.replaceChildren(el('span', 'text-muted small', 'Tekshirilmoqda…'));

                try {
                    const response = await fetch(urls.ping, { headers: { Accept: 'application/json' } });
                    const data = await response.json();
                    status.replaceChildren(el('span',
                        'badge ' + (data.ok ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis'),
                        (data.ok ? '✅ API ishlayapti' : '❌ API ishlamayapti') + ' · ' + data.ms + ' ms'));
                    if (!data.ok) uiToast(data.message, 'danger');
                } catch (e) {
                    status.replaceChildren(el('span', 'badge bg-danger-subtle text-danger-emphasis', '❌ Tekshirib bo\'lmadi'));
                } finally {
                    button.disabled = false;
                }
            });

            // ---------- Fayl tanlash va boshlash ----------
            const fileInput = document.getElementById('file-input');
            const dropzone = document.getElementById('dropzone');
            const startBtn = document.getElementById('start-btn');

            function showFile() {
                const file = fileInput.files[0];
                document.getElementById('file-name').textContent = file ? file.name : 'Excel faylni tanlang yoki shu yerga tashlang';
                dropzone.classList.toggle('file-uploaded', !!file);
                startBtn.disabled = !file;
            }

            fileInput.addEventListener('change', showFile);
            ['dragenter', 'dragover'].forEach(function (type) {
                dropzone.addEventListener(type, function (e) { e.preventDefault(); dropzone.classList.add('is-dragover'); });
            });
            ['dragleave', 'drop'].forEach(function (type) {
                dropzone.addEventListener(type, function () { dropzone.classList.remove('is-dragover'); });
            });
            dropzone.addEventListener('drop', function (e) {
                e.preventDefault();
                if (e.dataTransfer.files.length) {
                    fileInput.files = e.dataTransfer.files;
                    showFile();
                }
            });

            document.getElementById('start-form').addEventListener('submit', async function (e) {
                e.preventDefault();
                if (!fileInput.files[0]) return;

                const sizeMb = fileInput.files[0].size / 1048576;
                if (sizeMb > MAX_UPLOAD_MB) {
                    uiToast('Fayl ' + sizeMb.toFixed(1) + ' MB — serverga ' + MAX_UPLOAD_MB + ' MB gacha yuklash mumkin.', 'danger');
                    return;
                }

                const form = new FormData();
                form.append('file', fileInput.files[0]);
                startBtn.disabled = true;

                try {
                    const response = await fetch(urls.start, { method: 'POST', headers: { Accept: 'application/json' }, body: form });
                    const data = await response.json().catch(function () { return {}; });

                    if (!response.ok) {
                        const firstError = data.errors ? Object.values(data.errors)[0][0] : null;
                        uiToast(firstError || data.message || 'Xatolik: HTTP ' + response.status, 'danger');
                        startBtn.disabled = false;
                        return;
                    }

                    uiToast(data.message, 'success');
                    fileInput.value = '';
                    showFile();
                    refresh();
                    openOutput(data.run.id, data.run.file);
                } catch (error) {
                    uiToast('Yuklashda xatolik: ' + error.message, 'danger');
                    startBtn.disabled = false;
                }
            });

            // ---------- Ishlar tarixi ----------
            function renderRuns(runs) {
                const body = document.getElementById('runs-body');
                body.replaceChildren();

                if (!runs.length) {
                    const row = el('tr');
                    const cell = el('td', 'text-center text-muted py-4', 'Hali hech narsa yuklanmagan.');
                    cell.colSpan = 7;
                    row.append(cell);
                    body.append(row);
                    return;
                }

                runs.forEach(function (run) {
                    const row = el('tr');
                    const statusCell = el('td');
                    statusCell.append(badge(run.status));

                    const progressCell = el('td');
                    if (run.progress) {
                        const bar = el('div', 'progress run-progress mb-1');
                        const fill = el('div', 'progress-bar' + (run.active ? ' progress-bar-striped progress-bar-animated' : ''));
                        fill.style.width = percent(run.progress) + '%';
                        bar.append(fill);
                        const c = run.counts;
                        progressCell.append(bar, el('div', 'small text-muted',
                            run.progress.done + '/' + run.progress.total + ' · ✅ ' + c.same + ' · 🔁 ' + c.different +
                            ' · ❌ ' + (c.not_found + c.no_active) +
                            (c.pending ? ' · 🔎 ' + c.pending : '') +
                            (c.errors ? ' · ⚠️ ' + c.errors : '')));
                    } else {
                        progressCell.append(el('span', 'text-muted small', '—'));
                    }

                    if (run.inn && run.inn.total) {
                        progressCell.append(el('div', 'small text-muted', 'INN: ' + run.inn.done + '/' + run.inn.total + ' · ✅ ' + run.inn.found));
                    }

                    const actions = el('td', 'text-end text-nowrap');
                    const resultBtn = el('button', 'btn btn-sm btn-light', 'Natija');
                    resultBtn.type = 'button';
                    resultBtn.addEventListener('click', function () { openOutput(run.id, run.file); });
                    actions.append(resultBtn);

                    if (run.resumable) {
                        const resumeBtn = el('button', 'btn btn-sm btn-warning ms-1');
                        resumeBtn.type = 'button';
                        resumeBtn.title = 'To\'xtagan joyidan davom ettirish';
                        resumeBtn.append(el('i', 'fas fa-play me-1'), document.createTextNode('Davom ettirish'));
                        resumeBtn.addEventListener('click', function () { resumeRun(run); });
                        actions.append(resumeBtn);
                    }

                    if (run.downloadable) {
                        const link = el('a', 'btn btn-sm btn-primary ms-1');
                        link.href = urls.run + '/' + run.id + '/download';
                        link.append(el('i', 'fas fa-download me-1'), document.createTextNode('Excel'));
                        actions.append(link);
                    }

                    const fileCell = el('td', 'text-nowrap');
                    const fileName = el('span', 'd-inline-block text-truncate align-middle', run.file);
                    fileName.style.maxWidth = '220px';
                    fileName.title = run.file;
                    fileCell.append(fileName);

                    row.append(
                        el('td', 'text-muted', run.id),
                        fileCell,
                        statusCell,
                        progressCell,
                        el('td', 'd-none d-md-table-cell', run.user || '—'),
                        el('td', 'text-muted small d-none d-sm-table-cell', run.started_at || run.created_at),
                        actions
                    );
                    body.append(row);
                });
            }

            function resumeRun(run) {
                uiConfirm({
                    title: '#' + run.id + ' davom ettirilsinmi?',
                    message: 'Tekshirilgan raqamlar Mintrans\'ga qayta so\'ralmaydi (xato berganlari qayta so\'raladi), '
                        + 'INN tekshiruvi qolgan raqamlar uchun davom etadi va natija Excel\'i qaytadan yoziladi.',
                    icon: 'fa-play',
                    confirmText: 'Davom ettirish',
                    onConfirm: async function () {
                        const response = await fetch(urls.run + '/' + run.id + '/resume', {
                            method: 'POST',
                            headers: { Accept: 'application/json' },
                        });
                        const data = await response.json().catch(function () { return {}; });

                        if (!response.ok) return data.message || 'Xatolik: HTTP ' + response.status;

                        uiToast(data.message, 'success');
                        refresh();
                        openOutput(run.id, run.file);
                        return true;
                    },
                });
            }

            async function refresh() {
                try {
                    const response = await fetch(urls.runs, { headers: { Accept: 'application/json' } });
                    if (!response.ok) return;
                    const data = await response.json();

                    renderRuns(data.runs);
                    startBtn.disabled = !fileInput.files[0];
                    document.getElementById('worker-warning').classList.toggle('d-none',
                        !data.runs.some(function (run) { return run.status === 'queued' && run.queued_seconds > 60; }));

                    schedule(data.runs.some(function (run) { return run.active; }) ? 3000 : 15000);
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
                    if (line.startsWith('✅')) cls = 'log-line-found';
                    else if (line.startsWith('❌')) cls = 'log-line-missing';
                    else if (line.startsWith('⚠️')) cls = 'log-line-error';
                    else if (line.startsWith('🔎')) cls = 'log-line-pending';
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
                    document.createTextNode('#' + run.id + ' ' + run.file + ' '), badge(run.status));
                document.getElementById('output-stats').replaceChildren(countPills(run), innPills(run.inn));
                document.getElementById('output-bar').style.width = percent(run.progress) + '%';
                document.getElementById('output-bar').parentElement.classList.toggle('d-none', !run.progress);
                renderLog(run.output);

                if (run.active) setTimeout(loadOutput, 2000);
            }

            function openOutput(id, name) {
                openRunId = id;
                document.getElementById('output-title').textContent = '#' + id + ' ' + name;
                document.getElementById('output-body').textContent = 'Yuklanmoqda…';
                document.getElementById('output-stats').replaceChildren();
                modal.show();
                loadOutput();
            }

            document.getElementById('output-modal').addEventListener('hidden.bs.modal', function () { openRunId = null; });

            refresh();
        })();
    </script>
@endpush
