<?php
session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/layout.php';

if (!isset($_SESSION['user_login']) || !is_array($_SESSION['user_login'])) {
    header('Location: login.php');
    exit;
}

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (empty($_SESSION['csrf_import'])) {
    $_SESSION['csrf_import'] = bin2hex(random_bytes(32));
}
$csrfImport = $_SESSION['csrf_import'];

$userLogin = $_SESSION['user_login'];
$roleUser  = strtolower(trim((string) ($userLogin['role'] ?? '')));
$wilayahId = (isset($userLogin['wilayah_id']) && is_numeric($userLogin['wilayah_id']))
    ? (int) $userLogin['wilayah_id']
    : 0;

if ($wilayahId < 1 || $wilayahId > 7) {
    $wilayahId = 2;
}

// Cek apakah kolom wilayah_id tersedia pada tabel import_batches
$hasBatchWilayah = false;
try {
    $chkCol = $pdo->query("SHOW COLUMNS FROM import_batches LIKE 'wilayah_id'");
    $hasBatchWilayah = (bool) $chkCol->fetch();
} catch (Throwable $e) {
    $hasBatchWilayah = false;
}

if ($hasBatchWilayah) {
    $stmt = $pdo->prepare("
        SELECT id, nama_file, tanggal_impor, jumlah_baris, status, catatan
        FROM import_batches
        WHERE wilayah_id = :wid
        ORDER BY id DESC
        LIMIT 20
    ");
    $stmt->execute(['wid' => $wilayahId]);
} else {
    $stmt = $pdo->query("
        SELECT id, nama_file, tanggal_impor, jumlah_baris, status, catatan
        FROM import_batches
        ORDER BY id DESC
        LIMIT 20
    ");
}
$batches = $stmt->fetchAll();

$status = $_GET['status'] ?? '';
$pesan  = $_GET['pesan'] ?? '';

renderGgfHeader(
    'Impor Excel SAP',
    'Estate Plantation Group 1 · GREAT GIANT FOODS — Wilayah ' . $wilayahId . ' · Riwayat dan validasi data sumber',
    'import'
);
?>

<style>
.imp-card-title {
    margin: 0 0 8px;
    font-size: 17px;
    color: var(--ggf-green-dark);
}
.imp-desc {
    margin: 0 0 14px;
    font-size: 13.5px;
    color: var(--ggf-text);
}
.imp-file-input {
    display: block;
    width: 100%;
    padding: 13px 14px;
    margin: 10px 0 14px;
    border: 1px solid #cfd9d1;
    border-radius: 14px;
    background: #fff;
    font-size: 13px;
    color: var(--ggf-text);
}
.imp-file-input:focus {
    outline: none;
    border-color: var(--ggf-green);
    box-shadow: 0 0 0 2px rgba(30, 126, 52, 0.14);
}
.imp-muted {
    color: var(--ggf-muted);
    font-size: 12.5px;
    margin: 0 0 16px;
}
.imp-notice {
    padding: 14px 16px;
    margin-bottom: 18px;
    border-radius: 14px;
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    border: 1px solid #bfe0c8;
    font-size: 13.5px;
    font-weight: 600;
    overflow-wrap: anywhere;
}
.imp-notice.is-error {
    background: #fbe8e5;
    color: #9e3025;
    border-color: #f3c4bd;
}
.imp-table-wrap {
    max-height: 520px;
    overflow-y: auto;
    overflow-x: auto;
    border: 1px solid var(--ggf-line);
    border-radius: 16px;
    width: 100%;
    max-width: 100%;
    background: #fff;
}
table.imp-table {
    width: 100%;
    min-width: 780px;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 13px;
}
table.imp-table td:nth-child(5),
table.imp-table th:nth-child(5) {
    max-width: 360px;
    white-space: normal;
    word-break: break-word;
}
table.imp-table th:last-child,
table.imp-table td:last-child {
    position: sticky;
    right: 0;
    z-index: 15;
    background: #fff;
    box-shadow: -4px 0 8px rgba(0, 0, 0, 0.05);
}
table.imp-table thead th:last-child {
    z-index: 25;
    background: var(--ggf-green-soft);
}
table.imp-table th {
    position: sticky;
    top: 0;
    z-index: 20;
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    padding: 11px 12px;
    border-bottom: 2px solid #cdd9ce;
    box-shadow: 0 1px 0 #cdd9ce;
    text-align: left;
    white-space: nowrap;
}
table.imp-table td {
    padding: 11px 12px;
    border-bottom: 1px solid #edf0ed;
    text-align: left;
    vertical-align: middle;
    background: #fff;
}
table.imp-table tbody tr:hover td {
    background: #f8fbf8;
}
.imp-badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    background: var(--ggf-green-soft);
    color: var(--ggf-green-dark);
    border: 1px solid #bfe0c8;
    white-space: nowrap;
}
.imp-badge.is-failed {
    background: #fbe8e5;
    color: #9e3025;
    border-color: #f3c4bd;
}
.imp-btn-del {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 6px 13px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    color: #9e3025;
    background: #fbe8e5;
    border: 1px solid #f3c4bd;
    cursor: pointer;
    white-space: nowrap;
    transition: background-color 0.15s ease;
}
.imp-btn-del:hover {
    background: #f7d5cf;
}
.imp-empty {
    text-align: center;
    padding: 28px 12px;
    color: var(--ggf-muted);
}

/* Modal konfirmasi hapus batch di tengah layar */
.imp-modal-backdrop {
    position: fixed;
    inset: 0;
    z-index: 9999;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 18px;
    background: rgba(10, 22, 15, 0.58);
    backdrop-filter: blur(4px);
}
.imp-modal-backdrop.is-open {
    display: flex;
}
.imp-modal-card {
    width: 100%;
    max-width: 430px;
    background: var(--ggf-surface, #ffffff);
    color: var(--ggf-text, #16261c);
    border: 1px solid var(--ggf-line, #cfd9d1);
    border-top: 4px solid #b42318;
    border-radius: 22px;
    padding: 22px;
    box-shadow: 0 24px 56px rgba(0, 0, 0, 0.32);
    animation: impPopIn .15s ease-out;
}
@keyframes impPopIn {
    from { opacity: 0; transform: translateY(8px) scale(0.97); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
}
.imp-modal-head {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 10px;
}
.imp-modal-icon {
    width: 38px;
    height: 38px;
    border-radius: 999px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
    background: #fbe8e5;
    color: #9e3025;
    border: 1px solid #f3c4bd;
    font-weight: 800;
    font-size: 16px;
}
.imp-modal-title {
    margin: 0;
    font-size: 16px;
    font-weight: 700;
}
.imp-modal-msg {
    margin: 0 0 18px;
    font-size: 13.5px;
    line-height: 1.55;
    color: var(--ggf-muted, #55665c);
    word-break: break-word;
}
.imp-modal-msg strong {
    color: var(--ggf-text, #16261c);
}
.imp-modal-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
}
.imp-modal-btn {
    border-radius: 999px;
    padding: 8px 18px;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
    border: 1px solid var(--ggf-line, #cfd9d1);
    background: transparent;
    color: var(--ggf-text, #16261c);
}
.imp-modal-btn:hover {
    background: rgba(30, 126, 52, 0.08);
}
.imp-modal-danger {
    border: 0;
    background: #9e3025;
    color: #ffffff;
}
.imp-modal-danger:hover {
    background: #7f2219;
}

/* Dark mode */
:root[data-theme="dark"] .imp-card-title,
body[data-theme="dark"] .imp-card-title,
html.dark .imp-card-title,
body.dark .imp-card-title,
body.dark-mode .imp-card-title {
    color: #8ee09c;
}
:root[data-theme="dark"] .imp-file-input,
body[data-theme="dark"] .imp-file-input,
html.dark .imp-file-input,
body.dark .imp-file-input,
body.dark-mode .imp-file-input {
    background: #0d1811;
    color: #e8f1eb;
    border-color: #2c4b36;
}
:root[data-theme="dark"] .imp-notice,
body[data-theme="dark"] .imp-notice,
html.dark .imp-notice,
body.dark .imp-notice,
body.dark-mode .imp-notice {
    background: rgba(20, 91, 37, 0.35);
    border-color: #2f7d43;
    color: #a7f3b8;
}
:root[data-theme="dark"] .imp-notice.is-error,
body[data-theme="dark"] .imp-notice.is-error,
html.dark .imp-notice.is-error,
body.dark .imp-notice.is-error,
body.dark-mode .imp-notice.is-error {
    background: rgba(127, 29, 29, 0.35);
    border-color: #b91c1c;
    color: #fecaca;
}
:root[data-theme="dark"] .imp-table-wrap,
body[data-theme="dark"] .imp-table-wrap,
html.dark .imp-table-wrap,
body.dark .imp-table-wrap,
body.dark-mode .imp-table-wrap {
    background: #122117;
    border-color: #2c4b36;
}
:root[data-theme="dark"] table.imp-table th,
body[data-theme="dark"] table.imp-table th,
html.dark table.imp-table th,
body.dark table.imp-table th,
body.dark-mode table.imp-table th {
    background: #183020;
    color: #b7f0c2;
    border-bottom-color: #2c4b36;
    box-shadow: 0 1px 0 #2c4b36;
}
:root[data-theme="dark"] table.imp-table td,
body[data-theme="dark"] table.imp-table td,
html.dark table.imp-table td,
body.dark table.imp-table td,
body.dark-mode table.imp-table td {
    background: #122117;
    color: #e8f1eb;
    border-bottom-color: #233c2b;
}
:root[data-theme="dark"] table.imp-table thead th:last-child,
body[data-theme="dark"] table.imp-table thead th:last-child,
html.dark table.imp-table thead th:last-child,
body.dark table.imp-table thead th:last-child,
body.dark-mode table.imp-table thead th:last-child {
    background: #183020;
}
:root[data-theme="dark"] table.imp-table tbody td:last-child,
body[data-theme="dark"] table.imp-table tbody td:last-child,
html.dark table.imp-table tbody td:last-child,
body.dark table.imp-table tbody td:last-child,
body.dark-mode table.imp-table tbody td:last-child {
    background: #122117;
}
:root[data-theme="dark"] table.imp-table tbody tr:hover td,
body[data-theme="dark"] table.imp-table tbody tr:hover td,
html.dark table.imp-table tbody tr:hover td,
body.dark table.imp-table tbody tr:hover td,
body.dark-mode table.imp-table tbody tr:hover td {
    background: #182c1f;
}
:root[data-theme="dark"] .imp-badge,
body[data-theme="dark"] .imp-badge,
html.dark .imp-badge,
body.dark .imp-badge,
body.dark-mode .imp-badge {
    background: rgba(46, 160, 67, 0.2);
    color: #8ee09c;
    border-color: rgba(46, 160, 67, 0.45);
}
:root[data-theme="dark"] .imp-badge.is-failed,
body[data-theme="dark"] .imp-badge.is-failed,
html.dark .imp-badge.is-failed,
body.dark .imp-badge.is-failed,
body.dark-mode .imp-badge.is-failed,
:root[data-theme="dark"] .imp-btn-del,
body[data-theme="dark"] .imp-btn-del,
html.dark .imp-btn-del,
body.dark .imp-btn-del,
body.dark-mode .imp-btn-del {
    background: rgba(158, 48, 37, 0.25);
    color: #fca5a5;
    border-color: rgba(243, 196, 189, 0.35);
}
:root[data-theme="dark"] .imp-btn-del:hover,
body[data-theme="dark"] .imp-btn-del:hover,
html.dark .imp-btn-del:hover,
body.dark .imp-btn-del:hover,
body.dark-mode .imp-btn-del:hover {
    background: rgba(158, 48, 37, 0.4);
}
:root[data-theme="dark"] .imp-modal-card,
body[data-theme="dark"] .imp-modal-card,
html.dark .imp-modal-card,
body.dark .imp-modal-card,
body.dark-mode .imp-modal-card {
    background: #122117;
    color: #e8f1eb;
    border-color: #2c4b36;
}
:root[data-theme="dark"] .imp-modal-msg,
body[data-theme="dark"] .imp-modal-msg,
html.dark .imp-modal-msg,
body.dark .imp-modal-msg,
body.dark-mode .imp-modal-msg {
    color: #9eb3a5;
}
:root[data-theme="dark"] .imp-modal-msg strong,
body[data-theme="dark"] .imp-modal-msg strong,
html.dark .imp-modal-msg strong,
body.dark .imp-modal-msg strong,
body.dark-mode .imp-modal-msg strong {
    color: #e8f1eb;
}
:root[data-theme="dark"] .imp-modal-btn,
body[data-theme="dark"] .imp-modal-btn,
html.dark .imp-modal-btn,
body.dark .imp-modal-btn,
body.dark-mode .imp-modal-btn {
    border-color: #2c4b36;
    color: #e8f1eb;
}
:root[data-theme="dark"] .imp-modal-icon,
body[data-theme="dark"] .imp-modal-icon,
html.dark .imp-modal-icon,
body.dark .imp-modal-icon,
body.dark-mode .imp-modal-icon {
    background: rgba(158, 48, 37, 0.25);
    border-color: rgba(243, 196, 189, 0.3);
    color: #fca5a5;
}
</style>

<?php if ($pesan !== ''): ?>
    <div class="imp-notice <?= $status === 'gagal' ? 'is-error' : '' ?>">
        <?= h($pesan) ?>
    </div>
<?php endif; ?>

<section class="ggf-card">
    <h2 class="imp-card-title">Unggah file SAP (Wilayah <?= h($wilayahId) ?>)</h2>
    <p class="imp-desc">Format yang didukung: XLSX, XLS, CSV. File harus memiliki 18 kolom SAP pada baris pertama.</p>

    <form
        action="proses/import_excel.php"
        method="post"
        enctype="multipart/form-data"
    >
        <input type="hidden" name="csrf_token" value="<?= h($csrfImport) ?>">
        <input type="hidden" name="wilayah_id" value="<?= (int) $wilayahId ?>">
        <label for="file_excel" style="display:block;font-size:13px;font-weight:700;">Pilih file Excel</label>
        <input
            class="imp-file-input"
            type="file"
            id="file_excel"
            name="file_excel"
            accept=".xlsx,.xls,.csv"
            required
        >
        <p class="imp-muted">
            Data yang diimpor akan tersimpan ke scope <strong>Wilayah <?= h($wilayahId) ?></strong> (role: <?= h($roleUser ?: 'user') ?>). Baris identik pada wilayah yang sama akan dilewati otomatis.
        </p>
        <button type="submit" class="ggf-btn ggf-btn-primary">Validasi dan Impor</button>
    </form>
</section>

<section class="ggf-card">
    <h2 class="imp-card-title" style="margin-bottom:14px;">Riwayat impor — Wilayah <?= h($wilayahId) ?></h2>
    <div class="imp-table-wrap">
        <table class="imp-table">
            <thead>
                <tr>
                    <th>Waktu</th>
                    <th>Nama file</th>
                    <th>Baris tersimpan baru</th>
                    <th>Status</th>
                    <th>Catatan</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$batches): ?>
                <tr><td colspan="6" class="imp-empty">Belum ada riwayat impor untuk Wilayah <?= h($wilayahId) ?>.</td></tr>
            <?php else: ?>
                <?php foreach ($batches as $batch): ?>
                    <?php
                    $stLower = strtolower((string) ($batch['status'] ?? ''));
                    $isErrBatch = (str_contains($stLower, 'gagal') || str_contains($stLower, 'error'));
                    ?>
                    <tr>
                        <td><?= h($batch['tanggal_impor']) ?></td>
                        <td><strong><?= h($batch['nama_file']) ?></strong></td>
                        <td><?= number_format((int) $batch['jumlah_baris'], 0, ',', '.') ?></td>
                        <td>
                            <span class="imp-badge <?= $isErrBatch ? 'is-failed' : '' ?>">
                                <?= h($batch['status']) ?>
                            </span>
                        </td>
                        <td><?= h($batch['catatan'] ?? '-') ?></td>
                        <td>
                            <form
                                action="proses/hapus_batch.php"
                                method="post"
                                style="margin:0;"
                                class="form-hapus-batch"
                                data-nama="<?= h($batch['nama_file']) ?>"
                            >
                                <input type="hidden" name="csrf_token" value="<?= h($csrfImport) ?>">
                                <input type="hidden" name="batch_id" value="<?= (int) $batch['id'] ?>">
                                <input type="hidden" name="wilayah_id" value="<?= (int) $wilayahId ?>">
                                <button type="submit" class="imp-btn-del">Hapus</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<div id="impConfirmModal" class="imp-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="impConfirmTitle">
    <div class="imp-modal-card">
        <div class="imp-modal-head">
            <div class="imp-modal-icon">!</div>
            <h4 id="impConfirmTitle" class="imp-modal-title">Konfirmasi Hapus Batch</h4>
        </div>
        <p id="impConfirmMsg" class="imp-modal-msg"></p>
        <div class="imp-modal-actions">
            <button type="button" id="impConfirmBatal" class="imp-modal-btn">Batal</button>
            <button type="button" id="impConfirmYa" class="imp-modal-btn imp-modal-danger">Ya, Hapus</button>
        </div>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('impConfirmModal');
    var msgEl = document.getElementById('impConfirmMsg');
    var btnBatal = document.getElementById('impConfirmBatal');
    var btnYa = document.getElementById('impConfirmYa');
    if (!modal || !msgEl || !btnBatal || !btnYa) return;

    var targetForm = null;
    var lastFocus = null;

    function tutupModal() {
        modal.classList.remove('is-open');
        targetForm = null;
        if (lastFocus && typeof lastFocus.focus === 'function') {
            lastFocus.focus();
        }
        lastFocus = null;
    }

    document.querySelectorAll('.form-hapus-batch').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            if (form.dataset.confirmed === '1') {
                form.dataset.confirmed = '';
                return;
            }
            e.preventDefault();
            targetForm = form;
            lastFocus = document.activeElement;

            var namaFile = form.getAttribute('data-nama') || 'ini';
            msgEl.textContent = '';
            msgEl.append('Hapus riwayat impor ');
            var strong = document.createElement('strong');
            strong.textContent = namaFile;
            msgEl.append(strong);
            msgEl.append(' beserta seluruh data SAP dari batch ini?');

            modal.classList.add('is-open');
            btnBatal.focus();
        });
    });

    btnBatal.addEventListener('click', tutupModal);

    btnYa.addEventListener('click', function () {
        if (!targetForm) return;
        var form = targetForm;
        form.dataset.confirmed = '1';
        tutupModal();
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    });

    modal.addEventListener('click', function (e) {
        if (e.target === modal) tutupModal();
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('is-open')) {
            tutupModal();
        }
    });
})();
</script>

<?php renderGgfFooter(); ?>