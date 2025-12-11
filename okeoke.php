<?php

ini_set('display_errors', 1);
error_reporting(E_ALL);


$DB_HOST = 'localhost';
$DB_NAME = 'learning_catalog';
$DB_USER = 'root';
$DB_PASS = '';

try {
    $pdo = new PDO("mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8", $DB_USER, $DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Koneksi database gagal: " . $e->getMessage());
}


function dbFind($pdo, $table, $where, $select = '*')
{
    $stmt = $pdo->prepare("SELECT $select FROM $table WHERE $where LIMIT 1");
    $stmt->execute();
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: false;
}

function validateCodes($pdo, $codes_str, $kategori)
{
    if (empty($codes_str)) return ['valid' => true, 'codes' => [], 'errors' => []];
    $codes = array_map('trim', preg_split('/[;,|]/', $codes_str));
    $valid = $errors = [];
    foreach ($codes as $code) {
        if (empty($code)) continue;
        if (dbFind($pdo, '_learning_kategori', "kode='$code' AND kategori='$kategori' AND status='active'")) {
            $valid[] = $code;
        } else {
            $errors[] = ucfirst($kategori) . " code '{$code}' tidak ditemukan";
        }
    }
    return ['valid' => empty($errors), 'codes' => $valid, 'errors' => $errors];
}


$page = $_GET['page'] ?? 'upload';
$messages = $errors = [];
$inserted = $updated = $error_count = 0;


if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'upload') {
    $default_tahun = $_POST['tahun'] ?? date('Y');
    $default_id_klien = 1;
    $default_insert_by = 1;
    $userDelimiter = $_POST['delimiter'] ?? 'auto';

    if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
        $raw = file($_FILES['csv_file']['tmp_name'], FILE_IGNORE_NEW_LINES);

        if ($raw && count($raw) > 0) {
            $firstLineIdx = array_search(true, array_map(fn($l) => trim($l) !== '', $raw));

            if ($firstLineIdx !== false) {
                $rawHeaderLine = $raw[$firstLineIdx];
                $delimiter = ($userDelimiter === 'comma') ? ',' : (($userDelimiter === 'semicolon') ? ';' : (substr_count($rawHeaderLine, ';') > substr_count($rawHeaderLine, ',') ? ';' : ','));

                $header = str_getcsv($rawHeaderLine, $delimiter, '"');
                $header[0] = preg_replace('/^\x{FEFF}/u', '', $header[0]);

                $sql = "INSERT INTO _learning_katalog (id_klien,tahun,id_strategi,kategori_gesture,kategori_key_element,id_sekolah,kode,berkas,nama,metode,durasi_hari,jpl_total,metode1_id,metode1_jpl,metode2_id,metode2_jpl,metode3_id,metode3_jpl,daftar_level_karyawan,catatan_level_peserta,minimal_peserta,deskripsi,silabus,sasaran_pembelajaran,kata_kunci,status,pic,insert_by,rekomendasi_grup) VALUES (:id_klien,:tahun,:id_strategi,:kategori_gesture,:kategori_key_element,:id_sekolah,:kode,:berkas,:nama,:metode,:durasi_hari,:jpl_total,:metode1_id,:metode1_jpl,:metode2_id,:metode2_jpl,:metode3_id,:metode3_jpl,:daftar_level_karyawan,:catatan_level_peserta,:minimal_peserta,:deskripsi,:silabus,:sasaran_pembelajaran,:kata_kunci,:status,:pic,:insert_by,:rekomendasi_grup) ON DUPLICATE KEY UPDATE id_klien=VALUES(id_klien),tahun=VALUES(tahun),id_strategi=VALUES(id_strategi),kategori_gesture=VALUES(kategori_gesture),kategori_key_element=VALUES(kategori_key_element),id_sekolah=VALUES(id_sekolah),nama=VALUES(nama),metode=VALUES(metode),durasi_hari=VALUES(durasi_hari),jpl_total=VALUES(jpl_total),metode1_id=VALUES(metode1_id),metode1_jpl=VALUES(metode1_jpl),metode2_id=VALUES(metode2_id),metode2_jpl=VALUES(metode2_jpl),metode3_id=VALUES(metode3_id),metode3_jpl=VALUES(metode3_jpl),deskripsi=VALUES(deskripsi),silabus=VALUES(silabus),sasaran_pembelajaran=VALUES(sasaran_pembelajaran)";
                $stmt = $pdo->prepare($sql);

                for ($i = $firstLineIdx + 1; $i < count($raw); $i++) {
                    $line = trim($raw[$i]);
                    if (empty($line)) continue;

                    $row = str_getcsv($line, $delimiter, '"');
                    $rowNum = $i + 1;

                    if (count($row) !== count($header)) {
                        $errors[] = "Baris $rowNum: jumlah kolom tidak sama";
                        continue;
                    }

                    $kode_strategy = trim($row[1] ?? '');
                    $gestures = trim($row[2] ?? '');
                    $elements = trim($row[3] ?? '');
                    $nama = trim($row[4] ?? '');
                    $kode = trim($row[5] ?? '');
                    $akademi = trim($row[6] ?? '');
                    $sekolah = trim($row[7] ?? '');
                    $tujuan = trim($row[9] ?? '');
                    $pasca = trim($row[10] ?? '');
                    $silabus = trim($row[11] ?? '');
                    $peserta = trim($row[12] ?? '');
                    $durasi = trim($row[13] ?? '');
                    $jenis = trim($row[14] ?? '');
                    $m1 = trim($row[16] ?? '');
                    $j1 = trim($row[17] ?? '');
                    $m2 = trim($row[18] ?? '');
                    $j2 = trim($row[19] ?? '');
                    $m3 = trim($row[20] ?? '');
                    $j3 = trim($row[21] ?? '');

                    $rowErrors = [];

                    if (empty($kode)) $rowErrors[] = "Kode Pelatihan kosong";
                    if (empty($nama)) $rowErrors[] = "Nama Pelatihan kosong";
                    if (empty($sekolah)) $rowErrors[] = "Sekolah kosong";

                    $strategi = $id_strategi = $deskripsi = null;
                    if (!empty($kode_strategy)) {
                        $strategi = dbFind($pdo, '_learning_wallet_strategi', "kode='$kode_strategy' AND status='active'", 'id,nama_pilar,deskripsi');
                        if ($strategi) {
                            $id_strategi = $strategi['id'];
                            $deskripsi = $strategi['deskripsi'];
                        } else {
                            $rowErrors[] = "Strategi '$kode_strategy' tidak ditemukan";
                        }
                    }

                    $gesturesResult = validateCodes($pdo, $gestures, 'gesture');
                    $elementsResult = validateCodes($pdo, $elements, 'element');
                    if (!$gesturesResult['valid']) $rowErrors = array_merge($rowErrors, $gesturesResult['errors']);
                    if (!$elementsResult['valid']) $rowErrors = array_merge($rowErrors, $elementsResult['errors']);

                    $id_sekolah = $id_akademi = null;
                    if (!empty($sekolah)) {
                        $sekolahData = dbFind($pdo, '_learning_wallet_sekolah', "nama='$sekolah' AND status='active'", 'id,id_akademi');
                        if ($sekolahData) {
                            $id_sekolah = $sekolahData['id'];
                            $id_akademi = $sekolahData['id_akademi'];

                            if (!empty($akademi)) {
                                $akademiCheck = dbFind($pdo, '_learning_wallet_akademi', "nama='$akademi' AND status='active'", 'id');
                                if ($akademiCheck && $akademiCheck['id'] != $id_akademi) {
                                    $rowErrors[] = "Akademi tidak sesuai dengan Sekolah";
                                }
                            }
                        } else {
                            $rowErrors[] = "Sekolah '$sekolah' tidak ditemukan";
                        }
                    }

                    $metode1_id = $metode2_id = $metode3_id = 0;
                    if (!empty($m1)) {
                        $metode1 = dbFind($pdo, '_learning_kategori', "kode='$m1' AND kategori LIKE 'metode_belajar%' AND status='active'", 'id');
                        if ($metode1) $metode1_id = $metode1['id'];
                        else $rowErrors[] = "Metode '$m1' tidak ditemukan";
                    }
                    if (!empty($m2)) {
                        $metode2 = dbFind($pdo, '_learning_kategori', "kode='$m2' AND kategori LIKE 'metode_belajar%' AND status='active'", 'id');
                        if ($metode2) $metode2_id = $metode2['id'];
                        else $rowErrors[] = "Metode 2 '$m2' tidak ditemukan";
                    }
                    if (!empty($m3)) {
                        $metode3 = dbFind($pdo, '_learning_kategori', "kode='$m3' AND kategori LIKE 'metode_belajar%' AND status='active'", 'id');
                        if ($metode3) $metode3_id = $metode3['id'];
                        else $rowErrors[] = "Metode 3 '$m3' tidak ditemukan";
                    }

                    if (!empty($m1) && !empty($m2) && $m1 === $m2) {
                        $rowErrors[] = "Metode Pelatihan 1 dan 2 tidak boleh sama ($m1)";
                    }
                    if (!empty($m1) && !empty($m3) && $m1 === $m3) {
                        $rowErrors[] = "Metode Pelatihan 1 dan 3 tidak boleh sama ($m1)";
                    }
                    if (!empty($m2) && !empty($m3) && $m2 === $m3) {
                        $rowErrors[] = "Metode Pelatihan 2 dan 3 tidak boleh sama ($m2)";
                    }

                    if (!empty($rowErrors)) {
                        foreach ($rowErrors as $e) $errors[] = "Baris $rowNum: $e";
                        $error_count++;
                        continue;
                    }

                    $jpl_total = (int)($j1 ?: 0) + (int)($j2 ?: 0) + (int)($j3 ?: 0);
                    $jenis = !empty($jenis) ? $jenis : 'Online';
                    $durasi = !empty($durasi) ? (int)$durasi : 1;

                    try {
                        $existing = $pdo->query("SELECT id FROM _learning_katalog WHERE kode='$kode'")->fetchColumn();
                        $is_update = ($existing !== false);

                        $stmt->execute([
                            ':id_klien' => (int)$default_id_klien,
                            ':tahun' => (int)$default_tahun,
                            ':id_strategi' => (int)($id_strategi ?: 0),
                            ':kategori_gesture' => implode(',', $gesturesResult['codes']),
                            ':kategori_key_element' => implode(',', $elementsResult['codes']),
                            ':id_sekolah' => (int)($id_sekolah ?: 0),
                            ':kode' => $kode,
                            ':berkas' => 'default.png',
                            ':nama' => $nama,
                            ':metode' => $jenis,
                            ':durasi_hari' => $durasi,
                            ':jpl_total' => $jpl_total,
                            ':metode1_id' => $metode1_id,
                            ':metode1_jpl' => (int)($j1 ?: 0),
                            ':metode2_id' => $metode2_id,
                            ':metode2_jpl' => (int)($j2 ?: 0),
                            ':metode3_id' => $metode3_id,
                            ':metode3_jpl' => (int)($j3 ?: 0),
                            ':daftar_level_karyawan' => $peserta ?: '',
                            ':catatan_level_peserta' => '',
                            ':minimal_peserta' => 0,
                            ':deskripsi' => $deskripsi ?: '',
                            ':silabus' => $silabus ?: '',
                            ':sasaran_pembelajaran' => $tujuan ?: '',
                            ':penugasan_pasca_pelatihan' => $pasca ?: '',
                            ':kata_kunci' => '',
                            ':status' => 'active',
                            ':pic' => '-',
                            ':insert_by' => (int)$default_insert_by,
                            ':rekomendasi_grup' => 'umum'
                        ]);

                        if ($is_update) {
                            $updated++;
                            $messages[] = "✓ Baris $rowNum: UPDATED ($kode)";
                        } else {
                            $inserted++;
                            $messages[] = "✓ Baris $rowNum: DITAMBAHKAN ($kode)";
                        }
                    } catch (Exception $e) {
                        $errors[] = "Baris $rowNum: " . $e->getMessage();
                        $error_count++;
                    }
                }

                if ($inserted > 0 || $updated > 0) {
                    $summary = [];
                    if ($inserted > 0) $summary[] = "<strong>$inserted data ditambahkan</strong>";
                    if ($updated > 0) $summary[] = "<strong>$updated data di-update</strong>";
                    array_unshift($messages, "🎉 Import selesai! " . implode(", ", $summary));
                }
                if ($error_count > 0) {
                    $messages[] = "⚠ $error_count baris gagal";
                }
            }
        }
    } else {
        $errors[] = "File CSV tidak ditemukan";
    }
}

$data = $total = [];
if ($page === 'view') {
    try {
        $limit = 50;
        $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;

        $total = $pdo->query("SELECT COUNT(*) FROM _learning_katalog")->fetchColumn();

        $sql = "SELECT lk.id,lk.kode,lk.nama,lk.tahun,lk.status,lk.metode as metode_pelatihan,lws.nama_pilar as strategy_nama,lws.kode as strategy_kode,lk.kategori_gesture,lk.kategori_key_element,lwa.nama as akademi_nama,lwsk.nama as sekolah_nama,lk.deskripsi,lk.sasaran_pembelajaran,lk.penugasan_pasca_pelatihan,lk.silabus,lk.daftar_level_karyawan,lk.durasi_hari,lk.metode as jenis_pelatihan,lk.jpl_total,m1.nama as metode1_nama,lk.metode1_jpl,m2.nama as metode2_nama,lk.metode2_jpl,m3.nama as metode3_nama,lk.metode3_jpl,0 as harga FROM _learning_katalog lk LEFT JOIN _learning_wallet_strategi lws ON lk.id_strategi=lws.id LEFT JOIN _learning_wallet_sekolah lwsk ON lk.id_sekolah=lwsk.id LEFT JOIN _learning_wallet_akademi lwa ON lwsk.id_akademi=lwa.id LEFT JOIN _learning_kategori m1 ON lk.metode1_id=m1.id LEFT JOIN _learning_kategori m2 ON lk.metode2_id=m2.id LEFT JOIN _learning_kategori m3 ON lk.metode3_id=m3.id ORDER BY lk.id DESC LIMIT $limit OFFSET $offset";

        $data = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $errors[] = "Error: " . $e->getMessage();
    }
}
?>
<!doctype html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Learning Katalog Manager</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
    <style>
        body {
            background: #f8f9fa;
            font-size: 14px
        }

        .main-card {
            max-width: 1400px;
            margin: 2rem auto
        }

        pre {
            white-space: pre-wrap;
            background: #f4f4f4;
            padding: 1rem;
            border-radius: 4px;
            font-size: .85rem
        }

        .alert-errors {
            max-height: 400px;
            overflow-y: auto
        }

        .nav-tabs .nav-link {
            font-weight: 500
        }

        .table-responsive {
            max-height: 600px;
            overflow-y: auto
        }

        .table-sm th {
            background: #e9ecef;
            position: sticky;
            top: 0;
            z-index: 10
        }

        .table-sm td {
            vertical-align: middle
        }
    </style>
</head>

<body>
    <div class="container-fluid main-card">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h4 class="mb-0">📊 Learning Katalog Manager</h4>
            </div>

            <ul class="nav nav-tabs mt-0">
                <li class="nav-item"><a class="nav-link <?= $page === 'upload' ? 'active' : '' ?>" href="?page=upload">📤 Upload CSV</a></li>
                <li class="nav-item"><a class="nav-link <?= $page === 'view' ? 'active' : '' ?>" href="?page=view">📋 Lihat Data</a></li>
            </ul>

            <div class="card-body">
                <?php if ($page === 'upload'): ?>
                    <?php foreach ($messages as $m): ?>
                        <div class="alert alert-info"><?= $m ?></div>
                    <?php endforeach; ?>

                    <?php if (!empty($errors)): ?>
                        <div class="alert alert-danger alert-errors">
                            <strong>❌ Errors (<?= count($errors) ?>):</strong>
                            <pre><?php foreach ($errors as $e) echo htmlspecialchars($e) . "\n"; ?></pre>
                        </div>
                    <?php endif; ?>

                    <form method="post" enctype="multipart/form-data">
                        <div class="form-row">
                            <div class="form-group col-md-3">
                                <label><strong>Tahun</strong></label>
                                <input type="number" name="tahun" class="form-control" value="<?= htmlspecialchars($_POST['tahun'] ?? date('Y')) ?>" required>
                            </div>
                            <div class="form-group col-md-6">
                                <label><strong>Upload File (CSV)</strong></label>
                                <input type="file" name="csv_file" class="form-control-file" accept=".csv" required>
                            </div>
                            <div class="form-group col-md-3">
                                <label><strong>Delimiter CSV</strong></label>
                                <select name="delimiter" class="form-control">
                                    <option value="auto">Auto detect</option>
                                    <option value="comma">Comma (,)</option>
                                    <option value="semicolon">Semicolon (;)</option>
                                </select>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary btn-lg btn-block"><strong>📤 Upload & Proses CSV</strong></button>
                    </form>

                    <hr>

                    <div class="card">
                        <div class="card-body">
                            <h6><strong>💡 Catatan Penting:</strong></h6>
                            <ul class="small">
                                <li><strong>Auto-Fill:</strong> Akademi (dari Sekolah), Nama Strategy & Deskripsi (dari Kode Strategy)</li>
                                <li><strong>INSERT vs UPDATE:</strong> Cek Kode Pelatihan → ada = <span class="badge badge-warning">UPDATE</span>, tidak ada = <span class="badge badge-success">INSERT</span></li>
                                <li><strong>Field Wajib (3):</strong> Kode Pelatihan, Nama Pelatihan, Sekolah</li>
                                <li><strong>Field Optional:</strong> Sisanya boleh kosong (akan diisi default)</li>
                                <li>Kode metode: mb_w, mb_ict, mb_sl, mb_c, mb_m, mb_pa, mb_lo, mb_b</li>
                            </ul>
                        </div>
                    </div>

                <?php elseif ($page === 'view'): ?>
                    <div class="mb-3">
                        <h5>📋 Data Learning Katalog</h5>
                        <p class="text-muted">Total: <strong><?= $total ?></strong> | Ditampilkan: <strong><?= count($data) ?></strong></p>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-sm table-bordered table-hover">
                            <thead class="thead-light">
                                <tr>
                                    <th rowspan="2" style="vertical-align:middle;min-width:50px" class="text-center">No</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:200px" class="text-center">Nama Strategy</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:130px" class="text-center">Kode Strategy</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:130px" class="text-center">3 Dominant<br>Gestures</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:130px" class="text-center">3 Key<br>Elements</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:250px" class="text-center">Judul/Nama<br>Pelatihan</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:130px" class="text-center">Kode<br>Pelatihan</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:180px" class="text-center">Akademi</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:200px" class="text-center">Sekolah</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:250px" class="text-center">Deskripsi</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:250px" class="text-center">Tujuan<br>Pembelajaran</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:250px" class="text-center">Pasca Pelatihan</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:250px" class="text-center">Silabus</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:150px" class="text-center">Peserta</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:80px" class="text-center">Durasi<br>Hari</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:110px" class="text-center">Jenis Pelatihan<br>(Online/Offline/<br>Blended)</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:110px" class="text-center">Metode Pelatihan<br>(Online/Offline)</th>
                                    <th colspan="2" class="text-center" style="min-width:220px">Metode Pelatihan 1<br>(wajib ada)</th>
                                    <th colspan="2" class="text-center" style="min-width:220px">Metode Pelatihan 2<br>(optional)</th>
                                    <th colspan="2" class="text-center" style="min-width:220px">Metode Pelatihan 3<br>(optional)</th>
                                    <th rowspan="2" style="vertical-align:middle;min-width:130px" class="text-center">Harga<br>Pelatihan</th>
                                </tr>
                                <tr>
                                    <th class="text-center" style="min-width:150px">metode</th>
                                    <th class="text-center" style="min-width:70px">JPL</th>
                                    <th class="text-center" style="min-width:150px">metode</th>
                                    <th class="text-center" style="min-width:70px">JPL</th>
                                    <th class="text-center" style="min-width:150px">metode</th>
                                    <th class="text-center" style="min-width:70px">JPL</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data)): ?>
                                    <tr>
                                        <td colspan="23" class="text-center text-muted">
                                            <p class="my-3">Belum ada data</p><a href="?page=upload" class="btn btn-primary btn-sm">Upload CSV</a>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($data as $idx => $r):
                                        // Check duplicate metode
                                        $duplicate_warning = '';
                                        if (!empty($r['metode1_nama']) && !empty($r['metode2_nama']) && $r['metode1_nama'] === $r['metode2_nama']) {
                                            $duplicate_warning .= ' ⚠️ Metode 1 dan 2 sama!';
                                        }
                                        if (!empty($r['metode1_nama']) && !empty($r['metode3_nama']) && $r['metode1_nama'] === $r['metode3_nama']) {
                                            $duplicate_warning .= ' ⚠️ Metode 1 dan 3 sama!';
                                        }
                                        if (!empty($r['metode2_nama']) && !empty($r['metode3_nama']) && $r['metode2_nama'] === $r['metode3_nama']) {
                                            $duplicate_warning .= ' ⚠️ Metode 2 dan 3 sama!';
                                        }
                                    ?>
                                        <tr<?= $duplicate_warning ? ' class="table-warning"' : '' ?>>
                                            <td class="text-center" style="min-width:50px"><?= $offset + $idx + 1 ?></td>
                                            <td style="min-width:200px"><?= htmlspecialchars($r['strategy_nama'] ?? '-') ?></td>
                                            <td style="min-width:130px"><?= htmlspecialchars($r['strategy_kode'] ?? '-') ?></td>
                                            <td style="min-width:130px"><?= htmlspecialchars($r['kategori_gesture'] ?? '-') ?></td>
                                            <td style="min-width:130px"><?= htmlspecialchars($r['kategori_key_element'] ?? '-') ?></td>
                                            <td style="min-width:250px"><strong><?= htmlspecialchars($r['nama'] ?? '-') ?></strong></td>
                                            <td style="min-width:130px"><strong><?= htmlspecialchars($r['kode'] ?? '-') ?></strong></td>
                                            <td style="min-width:180px"><?= htmlspecialchars($r['akademi_nama'] ?? '-') ?></td>
                                            <td style="min-width:200px"><?= htmlspecialchars($r['sekolah_nama'] ?? '-') ?></td>
                                            <td style="min-width:250px" title="<?= htmlspecialchars($r['deskripsi'] ?? '') ?>"><?= htmlspecialchars(substr($r['deskripsi'] ?? '-', 0, 100)) ?><?= strlen($r['deskripsi'] ?? '') > 100 ? '...' : '' ?></td>
                                            <td style="min-width:250px" title="<?= htmlspecialchars($r['sasaran_pembelajaran'] ?? '') ?>"><?= htmlspecialchars(substr($r['sasaran_pembelajaran'] ?? '-', 0, 100)) ?><?= strlen($r['sasaran_pembelajaran'] ?? '') > 100 ? '...' : '' ?></td>
                                            <td style="min-width:250px" title="<?= htmlspecialchars($r['penugasan_pasca_pelatihan'] ?? '') ?>"><?= htmlspecialchars(substr($r['penugasan_pasca_pelatihan'] ?? '-', 0, 100)) ?><?= strlen($r['penugasan_pasca_pelatihan'] ?? '') > 100 ? '...' : '' ?></td>
                                            <td style="min-width:250px" title="<?= htmlspecialchars($r['silabus'] ?? '') ?>"><?= htmlspecialchars(substr($r['silabus'] ?? '-', 0, 100)) ?><?= strlen($r['silabus'] ?? '') > 100 ? '...' : '' ?></td>
                                            <td style="min-width:150px"><?= htmlspecialchars($r['daftar_level_karyawan'] ?? '-') ?></td>
                                            <td class="text-center" style="min-width:80px"><?= htmlspecialchars($r['durasi_hari'] ?? '-') ?></td>
                                            <td class="text-center" style="min-width:110px"><?= htmlspecialchars($r['jenis_pelatihan'] ?? '-') ?></td>
                                            <td class="text-center" style="min-width:110px"><?= htmlspecialchars($r['metode_pelatihan'] ?? '-') ?></td>
                                            <td class="text-center" style="min-width:150px"><?= htmlspecialchars($r['metode1_nama'] ?? '-') ?></td>
                                            <td class="text-center" style="min-width:70px"><strong><?= htmlspecialchars($r['metode1_jpl'] ?? '0') ?></strong></td>
                                            <td class="text-center" style="min-width:150px"><?= htmlspecialchars($r['metode2_nama'] ?? '-') ?></td>
                                            <td class="text-center" style="min-width:70px"><?= htmlspecialchars($r['metode2_jpl'] ?? '0') ?></td>
                                            <td class="text-center" style="min-width:150px"><?= htmlspecialchars($r['metode3_nama'] ?? '-') ?></td>
                                            <td class="text-center" style="min-width:70px"><?= htmlspecialchars($r['metode3_jpl'] ?? '0') ?></td>
                                            <td class="text-right" style="min-width:130px"><?= !empty($r['harga']) ? 'Rp ' . number_format($r['harga'], 0, ',', '.') : '−' ?></td>
                                            </tr>
                                            <?php if ($duplicate_warning): ?>
                                                <tr class="table-warning">
                                                    <td colspan="23" class="text-center"><small><strong><?= $duplicate_warning ?></strong></small></td>
                                                </tr>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($total > 50):
                        $totalPages = ceil($total / 50);
                        $currentPage = floor($offset / 50) + 1;
                    ?>
                        <nav>
                            <ul class="pagination justify-content-center">
                                <?php if ($currentPage > 1): ?>
                                    <li class="page-item"><a class="page-link" href="?page=view&offset=<?= ($currentPage - 2) * 50 ?>">«</a></li>
                                <?php endif; ?>
                                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                                    <?php if ($p == $currentPage): ?>
                                        <li class="page-item active"><span class="page-link"><?= $p ?></span></li>
                                    <?php elseif ($p == 1 || $p == $totalPages || abs($p - $currentPage) <= 2): ?>
                                        <li class="page-item"><a class="page-link" href="?page=view&offset=<?= ($p - 1) * 50 ?>"><?= $p ?></a></li>
                                    <?php elseif (abs($p - $currentPage) == 3): ?>
                                        <li class="page-item disabled"><span class="page-link">...</span></li>
                                    <?php endif; ?>
                                <?php endfor; ?>
                                <?php if ($currentPage < $totalPages): ?>
                                    <li class="page-item"><a class="page-link" href="?page=view&offset=<?= $currentPage * 50 ?>">»</a></li>
                                <?php endif; ?>
                            </ul>
                        </nav>
                    <?php endif; ?>

                <?php endif; ?>
            </div>
        </div>
    </div>
</body>

</html>