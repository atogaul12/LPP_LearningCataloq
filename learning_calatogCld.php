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

function findStrategiByKode($pdo, $kode)
{
  $st = $pdo->prepare("SELECT id, nama_pilar, deskripsi FROM _learning_wallet_strategi WHERE kode = ? AND status = 'active' LIMIT 1");
  $st->execute([trim($kode)]);
  return $st->fetch(PDO::FETCH_ASSOC) ?: false;
}

function findAkademiByName($pdo, $nama)
{
  $st = $pdo->prepare("SELECT id FROM _learning_wallet_akademi WHERE nama = ? AND status = 'active' LIMIT 1");
  $st->execute([trim($nama)]);
  return $st->fetchColumn() ?: false;
}

function findSekolahByNameAndAkademi($pdo, $nama_sekolah, $id_akademi = null)
{
  $st = $pdo->prepare("SELECT id, id_akademi, akademi FROM _learning_wallet_sekolah WHERE nama = ? AND status = 'active' LIMIT 1");
  $st->execute([trim($nama_sekolah)]);
  $row = $st->fetch(PDO::FETCH_ASSOC);

  if (!$row) return false;

  if ($id_akademi === null) {
    return $row;
  }

  if ($row['id_akademi'] != $id_akademi) {
    return ['error' => "Sekolah '{$nama_sekolah}' tidak sesuai dengan akademi (expected id_akademi={$id_akademi}, found={$row['id_akademi']})"];
  }

  return $row['id'];
}

function findAkademiBySekolah($pdo, $nama_sekolah)
{
  $st = $pdo->prepare("SELECT lwa.id, lwa.nama 
                        FROM _learning_wallet_sekolah lws
                        JOIN _learning_wallet_akademi lwa ON lws.id_akademi = lwa.id
                        WHERE lws.nama = ? AND lws.status = 'active' LIMIT 1");
  $st->execute([trim($nama_sekolah)]);
  return $st->fetch(PDO::FETCH_ASSOC) ?: false;
}

function validateGestureCodes($pdo, $codes_str)
{
  if (empty($codes_str)) return ['valid' => true, 'codes' => []];

  $codes = array_map('trim', preg_split('/[;,|]/', $codes_str));
  $valid_codes = [];
  $errors = [];

  foreach ($codes as $code) {
    if (empty($code)) continue;
    $st = $pdo->prepare("SELECT kode FROM _learning_kategori WHERE kode = ? AND kategori = 'gesture' AND status = 'active' LIMIT 1");
    $st->execute([$code]);
    if ($st->fetchColumn()) {
      $valid_codes[] = $code;
    } else {
      $errors[] = "Gesture code '{$code}' tidak ditemukan";
    }
  }

  return ['valid' => empty($errors), 'codes' => $valid_codes, 'errors' => $errors];
}

function validateElementCodes($pdo, $codes_str)
{
  if (empty($codes_str)) return ['valid' => true, 'codes' => []];

  $codes = array_map('trim', preg_split('/[;,|]/', $codes_str));
  $valid_codes = [];
  $errors = [];

  foreach ($codes as $code) {
    if (empty($code)) continue;
    $st = $pdo->prepare("SELECT kode FROM _learning_kategori WHERE kode = ? AND kategori = 'element' AND status = 'active' LIMIT 1");
    $st->execute([$code]);
    if ($st->fetchColumn()) {
      $valid_codes[] = $code;
    } else {
      $errors[] = "Element code '{$code}' tidak ditemukan";
    }
  }

  return ['valid' => empty($errors), 'codes' => $valid_codes, 'errors' => $errors];
}

function findMetodeByKode($pdo, $kode)
{
  if (empty($kode)) return false;
  $st = $pdo->prepare("SELECT id FROM _learning_kategori WHERE kode = ? AND kategori LIKE 'metode_belajar%' AND status = 'active' LIMIT 1");
  $st->execute([trim($kode)]);
  return $st->fetchColumn() ?: false;
}

function checkKodeUnique($pdo, $kode, $id = null)
{
  if ($id) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM _learning_katalog WHERE kode = ? AND id != ?");
    $st->execute([$kode, $id]);
  } else {
    $st = $pdo->prepare("SELECT COUNT(*) FROM _learning_katalog WHERE kode = ?");
    $st->execute([$kode]);
  }
  return $st->fetchColumn() == 0;
}


$requiredHeadersBase = [
  'Nama Strategy',
  'Kode Strategy',
  '3 Dominant Gestures',
  '3 Key Elements',
  'Judul/Nama Pelatihan',
  'Kode Pelatihan',
  'Akademi',
  'Sekolah',
  'Deskripsi',
  'Tujuan Pembelajaran',
  'Silabus',
  'Peserta',
  'Durasi Hari',
  'Jenis Pelatihan (Online/ Offline/ Blended)',
  'Metode Pelatihan (Online/Offline)',
  'Metode',
  'JPL',
  'Metode',
  'JPL',
  'Metode',
  'JPL',
  'Harga Pelatihan'
];

$messages = [];
$errors = [];
$inserted = 0;
$updated = 0;
$error_count = 0;
$debug = [];


$page = $_GET['page'] ?? 'upload';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'upload') {
  $userDelimiterChoice = $_POST['delimiter'] ?? 'auto';
  $default_tahun = $_POST['tahun'] ?? date('Y');
  $default_id_klien = $_POST['id_klien'] ?? 1;
  $default_insert_by = $_POST['insert_by'] ?? 1;

  if (!isset($_FILES['csv_file'])) {
    $errors[] = "File CSV tidak ditemukan pada upload.";
  } else {
    $file = $_FILES['csv_file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
      $errors[] = "Upload error code: " . $file['error'];
    }

    $tmp = $file['tmp_name'];
    if (!is_uploaded_file($tmp)) {
      $errors[] = "File tidak valid atau tidak ter-upload.";
    }

    if (empty($errors)) {
      $raw = file($tmp, FILE_IGNORE_NEW_LINES);
      if ($raw === false || count($raw) === 0) {
        $errors[] = "File CSV kosong atau tidak dapat dibaca.";
      } else {

        $firstLineIdx = null;
        foreach ($raw as $i => $line) {
          if (trim($line) === '') continue;
          $firstLineIdx = $i;
          break;
        }

        if ($firstLineIdx === null) {
          $errors[] = "Tidak menemukan header (file hanya berisi baris kosong).";
        } else {
          $rawHeaderLine = $raw[$firstLineIdx];

          $detectedDelimiter = ',';
          if ($userDelimiterChoice === 'comma') {
            $detectedDelimiter = ',';
          } elseif ($userDelimiterChoice === 'semicolon') {
            $detectedDelimiter = ';';
          } else {
            $countComma = substr_count($rawHeaderLine, ',');
            $countSemi = substr_count($rawHeaderLine, ';');
            $detectedDelimiter = ($countSemi > $countComma) ? ';' : ',';
          }

          $debug['detectedDelimiter'] = $detectedDelimiter;

          $header = str_getcsv($rawHeaderLine, $detectedDelimiter, '"');
          if (isset($header[0])) {
            $header[0] = preg_replace('/^\x{FEFF}/u', '', $header[0]);
          }
          $cleanHeader = array_map('trim', $header);
          $debug['parsedHeader'] = $cleanHeader;

          $debug['sampleParsedRows'] = [];
          $maxSample = min(count($raw) - $firstLineIdx - 1, 3);
          for ($k = 0; $k < $maxSample; $k++) {
            $r = $raw[$firstLineIdx + 1 + $k] ?? '';
            if (trim($r) === '') continue;
            $debug['sampleParsedRows'][] = [
              'raw' => $r,
              'parsed' => str_getcsv($r, $detectedDelimiter, '"')
            ];
          }

          $insertSql = "INSERT INTO _learning_katalog
                    (id_klien, tahun, id_strategi, kategori_gesture, kategori_key_element, id_sekolah, kode, berkas, nama, metode, durasi_hari, jpl_total, metode1_id, metode1_jpl, metode2_id, metode2_jpl, metode3_id, metode3_jpl, daftar_level_karyawan, catatan_level_peserta, minimal_peserta, deskripsi, silabus, sasaran_pembelajaran, kata_kunci, status, pic, insert_by, rekomendasi_grup)
                    VALUES
                    (:id_klien, :tahun, :id_strategi, :kategori_gesture, :kategori_key_element, :id_sekolah, :kode, :berkas, :nama, :metode, :durasi_hari, :jpl_total, :metode1_id, :metode1_jpl, :metode2_id, :metode2_jpl, :metode3_id, :metode3_jpl, :daftar_level_karyawan, :catatan_level_peserta, :minimal_peserta, :deskripsi, :silabus, :sasaran_pembelajaran, :kata_kunci, :status, :pic, :insert_by, :rekomendasi_grup)
                    ON DUPLICATE KEY UPDATE
                    id_klien=VALUES(id_klien), tahun=VALUES(tahun), id_strategi=VALUES(id_strategi), kategori_gesture=VALUES(kategori_gesture), kategori_key_element=VALUES(kategori_key_element), id_sekolah=VALUES(id_sekolah), berkas=VALUES(berkas), nama=VALUES(nama), metode=VALUES(metode), durasi_hari=VALUES(durasi_hari), jpl_total=VALUES(jpl_total), metode1_id=VALUES(metode1_id), metode1_jpl=VALUES(metode1_jpl), metode2_id=VALUES(metode2_id), metode2_jpl=VALUES(metode2_jpl), metode3_id=VALUES(metode3_id), metode3_jpl=VALUES(metode3_jpl), daftar_level_karyawan=VALUES(daftar_level_karyawan), catatan_level_peserta=VALUES(catatan_level_peserta), minimal_peserta=VALUES(minimal_peserta), deskripsi=VALUES(deskripsi), silabus=VALUES(silabus), sasaran_pembelajaran=VALUES(sasaran_pembelajaran), kata_kunci=VALUES(kata_kunci), status=VALUES(status), pic=VALUES(pic), rekomendasi_grup=VALUES(rekomendasi_grup)";
          $insStmt = $pdo->prepare($insertSql);

          for ($i = $firstLineIdx + 1; $i < count($raw); $i++) {
            $rawLine = $raw[$i];
            $rowNumber = $i + 1;
            if (trim($rawLine) === '') continue;

            $parsed = str_getcsv($rawLine, $detectedDelimiter, '"');

            if (count($parsed) !== count($cleanHeader)) {
              $errors[] = "Baris {$rowNumber}: jumlah kolom tidak sama dengan header. Header=" . count($cleanHeader) . ", Data=" . count($parsed);
              continue;
            }

            $nama_strategy_csv = isset($parsed[0]) ? trim($parsed[0]) : '';
            $kode_strategy = isset($parsed[1]) ? trim($parsed[1]) : '';
            $gestures_raw = isset($parsed[2]) ? trim($parsed[2]) : '';
            $elements_raw = isset($parsed[3]) ? trim($parsed[3]) : '';
            $nama_pelatihan = isset($parsed[4]) ? trim($parsed[4]) : '';
            $kode_pelatihan = isset($parsed[5]) ? trim($parsed[5]) : '';
            $akademi_nama = isset($parsed[6]) ? trim($parsed[6]) : '';
            $sekolah_nama = isset($parsed[7]) ? trim($parsed[7]) : '';
            $deskripsi_csv = isset($parsed[8]) ? trim($parsed[8]) : '';
            $tujuan = isset($parsed[9]) ? trim($parsed[9]) : '';
            $silabus = isset($parsed[10]) ? trim($parsed[10]) : '';
            $peserta = isset($parsed[11]) ? trim($parsed[11]) : '';
            $durasi_hari = isset($parsed[12]) ? trim($parsed[12]) : '';
            $jenis_pelatihan = isset($parsed[13]) ? trim($parsed[13]) : '';
            // $parsed[14] = Metode Pelatihan umum (skip)
            $metode1_kode = isset($parsed[15]) ? trim($parsed[15]) : '';
            $jpl1 = isset($parsed[16]) ? trim($parsed[16]) : '';
            $metode2_kode = isset($parsed[17]) ? trim($parsed[17]) : '';
            $jpl2 = isset($parsed[18]) ? trim($parsed[18]) : '0';
            $metode3_kode = isset($parsed[19]) ? trim($parsed[19]) : '';
            $jpl3 = isset($parsed[20]) ? trim($parsed[20]) : '0';
            $harga = isset($parsed[21]) ? trim($parsed[21]) : '0';

            $rowErrors = [];

            $strategi_data = false;
            $id_strategi = null;
            $nama_strategy = '';
            $deskripsi_strategi = '';

            if (empty($kode_strategy)) {
              $rowErrors[] = "kolom Kode Strategy kosong";
            } else {
              $strategi_data = findStrategiByKode($pdo, $kode_strategy);
              if (!$strategi_data) {
                $rowErrors[] = "Kode Strategy '{$kode_strategy}' tidak ditemukan";
              } else {
                $id_strategi = $strategi_data['id'];
                $nama_strategy = $strategi_data['nama_pilar'];
                $deskripsi_strategi = $strategi_data['deskripsi'];
              }
            }

            $gestureResult = validateGestureCodes($pdo, $gestures_raw);
            if (!$gestureResult['valid']) {
              $rowErrors = array_merge($rowErrors, $gestureResult['errors']);
            }

            $elementResult = validateElementCodes($pdo, $elements_raw);
            if (!$elementResult['valid']) {
              $rowErrors = array_merge($rowErrors, $elementResult['errors']);
            }

            if (empty($nama_pelatihan)) {
              $rowErrors[] = "kolom Judul/Nama Pelatihan masih kosong";
            }

            if (empty($kode_pelatihan)) {
              $rowErrors[] = "kolom Kode Pelatihan masih kosong";
            }

            $id_akademi = null;
            $id_sekolah = null;

            if (!empty($sekolah_nama)) {
              $sekolah_data = findSekolahByNameAndAkademi($pdo, $sekolah_nama);

              if (!$sekolah_data) {
                $rowErrors[] = "Sekolah '{$sekolah_nama}' tidak ditemukan";
              } else {
                $id_sekolah = $sekolah_data['id'];
                $id_akademi = $sekolah_data['id_akademi'];

                if (!empty($akademi_nama)) {
                  $akademi_check = findAkademiByName($pdo, $akademi_nama);
                  if ($akademi_check && $akademi_check != $id_akademi) {
                    $rowErrors[] = "Akademi '{$akademi_nama}' tidak sesuai dengan Sekolah '{$sekolah_nama}'";
                  }
                }
              }
            } elseif (!empty($akademi_nama)) {
              $id_akademi = findAkademiByName($pdo, $akademi_nama);
              if (!$id_akademi) {
                $rowErrors[] = "Akademi '{$akademi_nama}' tidak ditemukan";
              } else {
                $rowErrors[] = "kolom Sekolah wajib diisi";
              }
            } else {
              $rowErrors[] = "kolom Sekolah wajib diisi";
            }

            if (empty($durasi_hari) || !is_numeric($durasi_hari) || $durasi_hari <= 0) {
              $rowErrors[] = "kolom Durasi Hari harus integer > 0";
            }

            if (empty($jenis_pelatihan) || !in_array($jenis_pelatihan, ['Online', 'Offline', 'Blended'])) {
              $rowErrors[] = "kolom Jenis Pelatihan harus Online/Offline/Blended";
            }

            $metode1_id = 0;
            if (!empty($metode1_kode)) {
              $metode1_id = findMetodeByKode($pdo, $metode1_kode);
              if (!$metode1_id) {
                $rowErrors[] = "Metode '{$metode1_kode}' tidak ditemukan";
              }

              if (!empty($jpl1) && (!is_numeric($jpl1) || $jpl1 <= 0)) {
                $rowErrors[] = "kolom JPL 1 harus integer > 0";
              }
            }

            $metode2_id = 0;
            if (!empty($metode2_kode)) {
              $metode2_id = findMetodeByKode($pdo, $metode2_kode);
              if (!$metode2_id) {
                $rowErrors[] = "Metode 2 '{$metode2_kode}' tidak ditemukan";
              }
            }

            $metode3_id = 0;
            if (!empty($metode3_kode)) {
              $metode3_id = findMetodeByKode($pdo, $metode3_kode);
              if (!$metode3_id) {
                $rowErrors[] = "Metode 3 '{$metode3_kode}' tidak ditemukan";
              }
            }

            if (!empty($rowErrors)) {
              foreach ($rowErrors as $re) {
                $errors[] = "Data baris {$rowNumber} salah, {$re}";
              }
              $debug['failed_rows'][] = [
                'line' => $rowNumber,
                'errors' => $rowErrors
              ];
              continue;
            }

            $jpl_total = (int)($jpl1 ?: 0) + (int)($jpl2 ?: 0) + (int)($jpl3 ?: 0);

            try {
              $checkStmt = $pdo->prepare("SELECT id FROM _learning_katalog WHERE kode = ?");
              $checkStmt->execute([$kode_pelatihan]);
              $existing_id = $checkStmt->fetchColumn();

              $is_update = ($existing_id !== false);

              $jenis_pelatihan = !empty($jenis_pelatihan) ? $jenis_pelatihan : 'Online';
              $durasi_hari = !empty($durasi_hari) ? (int)$durasi_hari : 1;

              $insStmt->execute([
                ':id_klien' => (int)$default_id_klien,
                ':tahun' => (int)$default_tahun,
                ':id_strategi' => (int)($id_strategi ?: 0),
                ':kategori_gesture' => implode(',', $gestureResult['codes']),
                ':kategori_key_element' => implode(',', $elementResult['codes']),
                ':id_sekolah' => (int)($id_sekolah ?: 0),
                ':kode' => $kode_pelatihan,
                ':berkas' => 'default.png',
                ':nama' => $nama_pelatihan,
                ':metode' => $jenis_pelatihan,
                ':durasi_hari' => $durasi_hari,
                ':jpl_total' => $jpl_total,
                ':metode1_id' => (int)$metode1_id,
                ':metode1_jpl' => (int)($jpl1 ?: 0),
                ':metode2_id' => (int)$metode2_id,
                ':metode2_jpl' => (int)($jpl2 ?: 0),
                ':metode3_id' => (int)$metode3_id,
                ':metode3_jpl' => (int)($jpl3 ?: 0),
                ':daftar_level_karyawan' => $peserta ?: '',
                ':catatan_level_peserta' => '',
                ':minimal_peserta' => 0,
                ':deskripsi' => $deskripsi_strategi ?: '',
                ':silabus' => $silabus ?: '',
                ':sasaran_pembelajaran' => $tujuan ?: '',
                ':kata_kunci' => '',
                ':status' => 'active',
                ':pic' => '-',
                ':insert_by' => (int)$default_insert_by,
                ':rekomendasi_grup' => 'umum'
              ]);

              if ($is_update) {
                $updated++;
                $messages[] = "✓ Baris {$rowNumber}: Data UPDATED (Kode: {$kode_pelatihan})";
              } else {
                $inserted++;
                $messages[] = "✓ Baris {$rowNumber}: Data DITAMBAHKAN (Kode: {$kode_pelatihan})";
              }
            } catch (Exception $e) {
              $errors[] = "Gagal memasukkan baris {$rowNumber}: " . $e->getMessage();
              $error_count++;
              $debug['insert_exception'][] = [
                'line' => $rowNumber,
                'exception' => $e->getMessage()
              ];
            }
          }

          // Final message
          if ($inserted > 0 || $updated > 0) {
            $summary = [];
            if ($inserted > 0) $summary[] = "<strong>{$inserted} data baru ditambahkan</strong>";
            if ($updated > 0) $summary[] = "<strong>{$updated} data di-update</strong>";
            array_unshift($messages, "🎉 Import selesai! " . implode(", ", $summary));
          }
          if (!empty($errors)) {
            $messages[] = "⚠ Total {$error_count} baris gagal diproses (lihat detail di bawah)";
          }
        }
      }
    }
  }
}

if ($page === 'view') {
  $limit = 50;
  $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;


  $countStmt = $pdo->query("SELECT COUNT(*) FROM _learning_katalog WHERE status = 'aktif'");
  $total = $countStmt->fetchColumn();

  $sql = "SELECT 
        lk.id,
        lk.kode,
        lk.nama,
        lk.tahun,
        lk.status,
        lws.nama_pilar as strategy_nama,
        lws.kode as strategy_kode,
        lk.kategori_gesture,
        lk.kategori_key_element,
        lwa.nama as akademi_nama,
        lwsk.nama as sekolah_nama,
        lk.deskripsi,
        lk.sasaran_pembelajaran,
        lk.silabus,
        lk.daftar_level_karyawan,
        lk.durasi_hari,
        lk.metode as jenis_pelatihan,
        lk.jpl_total,
        m1.kode as metode1_kode,
        lk.metode1_jpl,
        m2.kode as metode2_kode,
        lk.metode2_jpl,
        m3.kode as metode3_kode,
        lk.metode3_jpl
    FROM _learning_katalog lk
    LEFT JOIN _learning_wallet_strategi lws ON lk.id_strategi = lws.id
    LEFT JOIN _learning_wallet_sekolah lwsk ON lk.id_sekolah = lwsk.id
    LEFT JOIN _learning_wallet_akademi lwa ON lwsk.id_akademi = lwa.id
    LEFT JOIN _learning_kategori m1 ON lk.metode1_id = m1.id
    LEFT JOIN _learning_kategori m2 ON lk.metode2_id = m2.id
    LEFT JOIN _learning_kategori m3 ON lk.metode3_id = m3.id
    ORDER BY lk.id DESC
    LIMIT {$limit} OFFSET {$offset}";

  $dataStmt = $pdo->query($sql);
  $data = $dataStmt->fetchAll(PDO::FETCH_ASSOC);

  $debug['total_fetched'] = count($data);
  $debug['sql_query'] = $sql;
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
      font-size: 14px;
    }

    .main-card {
      max-width: 1400px;
      margin: 2rem auto;
    }

    pre {
      white-space: pre-wrap;
      background: #f4f4f4;
      padding: 1rem;
      border-radius: 4px;
      font-size: 0.85rem;
    }

    .alert-errors {
      max-height: 400px;
      overflow-y: auto;
    }

    .nav-tabs .nav-link {
      font-weight: 500;
    }

    .table-responsive {
      max-height: 600px;
      overflow-y: auto;
    }

    .table-sm th {
      background: #e9ecef;
      position: sticky;
      top: 0;
      z-index: 10;
    }

    .table-sm td {
      vertical-align: middle;
    }
  </style>
</head>

<body>
  <div class="container-fluid main-card">
    <div class="card shadow-sm">
      <div class="card-header bg-primary text-white">
        <h4 class="mb-0">📊 Learning Katalog Manager</h4>
      </div>

      <ul class="nav nav-tabs mt-0" role="tablist">
        <li class="nav-item">
          <a class="nav-link <?= $page === 'upload' ? 'active' : '' ?>" href="?page=upload">📤 Upload CSV</a>
        </li>
        <li class="nav-item">
          <a class="nav-link <?= $page === 'view' ? 'active' : '' ?>" href="?page=view">📋 Lihat Data</a>
        </li>
      </ul>

      <div class="card-body">

        <?php if ($page === 'upload'): ?>
          <!-- UPLOAD PAGE -->
          <?php foreach ($messages as $m): ?>
            <div class="alert alert-info"><?= htmlspecialchars($m) ?></div>
          <?php endforeach; ?>

          <?php if (!empty($errors)): ?>
            <div class="alert alert-danger alert-errors">
              <strong>❌ Errors (<?= count($errors) ?>):</strong>
              <pre><?php foreach ($errors as $e) echo htmlspecialchars($e) . PHP_EOL; ?></pre>
            </div>
          <?php endif; ?>

          <form method="post" enctype="multipart/form-data">
            <div class="form-row">
              <div class="form-group col-md-2">
                <label><strong>Tahun</strong></label>
                <input type="number" name="tahun" class="form-control" value="<?= htmlspecialchars($_POST['tahun'] ?? date('Y')) ?>" required>
              </div>
              <div class="form-group col-md-2">
                <label><strong>ID Klien</strong></label>
                <input type="number" name="id_klien" class="form-control" value="<?= htmlspecialchars($_POST['id_klien'] ?? '1') ?>" required>
              </div>
              <div class="form-group col-md-2">
                <label><strong>Insert By</strong></label>
                <input type="number" name="insert_by" class="form-control" value="<?= htmlspecialchars($_POST['insert_by'] ?? '1') ?>" required>
              </div>
              <div class="form-group col-md-4">
                <label><strong>File CSV</strong></label>
                <input type="file" name="csv_file" class="form-control-file" accept=".csv,.txt" required>
              </div>
              <div class="form-group col-md-2">
                <label><strong>Delimiter</strong></label>
                <select name="delimiter" class="form-control">
                  <option value="auto">Auto detect</option>
                  <option value="comma">Comma (,)</option>
                  <option value="semicolon">Semicolon (;)</option>
                </select>
              </div>
            </div>
            <button type="submit" class="btn btn-primary btn-lg btn-block">
              <strong>📤 Upload & Proses CSV</strong>
            </button>
          </form>

          <hr>

          <div class="card">
            <div class="card-body">
              <h6><strong>📋 Format CSV yang Dibutuhkan:</strong></h6>
              <p class="mb-2">Header CSV harus menggunakan nama-nama berikut (urutan bebas, case-insensitive):</p>
              <div class="table-responsive">
                <table class="table table-sm table-bordered">
                  <thead>
                    <tr>
                      <th>No</th>
                      <th>Nama Kolom CSV</th>
                      <th>Keterangan</th>
                      <th>Contoh</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr>
                      <td>1</td>
                      <td>Nama Strategy</td>
                      <td>AUTO-FILL dari strategi (bisa dikosongkan)</td>
                      <td>-</td>
                    </tr>
                    <tr>
                      <td>2</td>
                      <td>Kode Strategy</td>
                      <td>Kode strategi (lookup ke tabel strategi)</td>
                      <td>PTPN1.PU1.1A</td>
                    </tr>
                    <tr>
                      <td>3</td>
                      <td>3 Dominant Gestures</td>
                      <td>Kode gesture, pisah koma/semicolon</td>
                      <td>OM,EX</td>
                    </tr>
                    <tr>
                      <td>4</td>
                      <td>3 Key Elements</td>
                      <td>Kode element, pisah koma/semicolon</td>
                      <td>LCL,IQM</td>
                    </tr>
                    <tr>
                      <td>5</td>
                      <td>Judul/Nama Pelatihan</td>
                      <td>Nama pelatihan (wajib) - "Lorem ipsum..."</td>
                      <td>Lorem ipsum dolor sit amet</td>
                    </tr>
                    <tr>
                      <td>6</td>
                      <td>Kode Pelatihan</td>
                      <td>Kode unik pelatihan (wajib)</td>
                      <td>TRN-2025-001</td>
                    </tr>
                    <tr>
                      <td>7</td>
                      <td>Akademi</td>
                      <td>Nama akademi (lookup ke tabel akademi)</td>
                      <td>Finance Academy</td>
                    </tr>
                    <tr>
                      <td>8</td>
                      <td>Sekolah</td>
                      <td>Nama sekolah (harus cocok dengan akademi)</td>
                      <td>Keuangan dan Akuntansi</td>
                    </tr>
                    <tr>
                      <td>9</td>
                      <td>Deskripsi</td>
                      <td>AUTO-FILL dari strategi (bisa dikosongkan)</td>
                      <td>-</td>
                    </tr>
                    <tr>
                      <td>10</td>
                      <td>Tujuan Pembelajaran</td>
                      <td>Sasaran pembelajaran</td>
                      <td>Peserta mampu...</td>
                    </tr>
                    <tr>
                      <td>11</td>
                      <td>Silabus</td>
                      <td>Silabus pelatihan</td>
                      <td>Modul 1|Modul 2</td>
                    </tr>
                    <tr>
                      <td>12</td>
                      <td>Peserta</td>
                      <td>Level karyawan peserta</td>
                      <td>Manajer|Supervisor</td>
                    </tr>
                    <tr>
                      <td>13</td>
                      <td>Durasi Hari</td>
                      <td>Durasi dalam hari (integer > 0)</td>
                      <td>3</td>
                    </tr>
                    <tr>
                      <td>14</td>
                      <td>Jenis Pelatihan (Online/ Offline/ Blended)</td>
                      <td>Online/Offline/Blended</td>
                      <td>Blended</td>
                    </tr>
                    <tr>
                      <td>15</td>
                      <td>Metode Pelatihan (Online/Offline)</td>
                      <td>Metode umum (optional, bisa dikosongkan)</td>
                      <td>-</td>
                    </tr>
                    <tr>
                      <td>16</td>
                      <td>Metode</td>
                      <td>Kode metode 1 (wajib, ex: mb_w)</td>
                      <td>mb_w</td>
                    </tr>
                    <tr>
                      <td>17</td>
                      <td>JPL</td>
                      <td>JPL untuk metode 1 (integer > 0)</td>
                      <td>16</td>
                    </tr>
                    <tr>
                      <td>18</td>
                      <td>Metode</td>
                      <td>Kode metode 2 (optional)</td>
                      <td>mb_lo</td>
                    </tr>
                    <tr>
                      <td>19</td>
                      <td>JPL</td>
                      <td>JPL untuk metode 2 (optional)</td>
                      <td>8</td>
                    </tr>
                    <tr>
                      <td>20</td>
                      <td>Metode</td>
                      <td>Kode metode 3 (optional)</td>
                      <td>mb_sl</td>
                    </tr>
                    <tr>
                      <td>21</td>
                      <td>JPL</td>
                      <td>JPL untuk metode 3 (optional)</td>
                      <td>8</td>
                    </tr>
                    <tr>
                      <td>22</td>
                      <td>Harga Pelatihan</td>
                      <td>Harga (optional)</td>
                      <td>5000000</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <h6 class="mt-3"><strong>💡 Catatan Penting:</strong></h6>
              <ul class="small">
                <li><strong>Auto-Fill Akademi dari Sekolah:</strong> Jika Anda isi Sekolah, kolom Akademi akan otomatis terisi (bisa dikosongkan di CSV)</li>
                <li><strong>Nama Strategy & Deskripsi</strong> → AUTO-FILL dari tabel strategi berdasarkan Kode Strategy (bisa dikosongkan di CSV)</li>
                <li><strong>INSERT vs UPDATE:</strong> Sistem cek Kode Pelatihan → jika sudah ada di database = <span class="badge badge-warning">UPDATE</span>, jika belum ada = <span class="badge badge-success">INSERT BARU</span></li>
                <li><strong>Field Optional:</strong> Anda tidak harus mengisi semua kolom! Field yang boleh kosong:
                  <ul>
                    <li>Nama Strategy, Akademi, Deskripsi (auto-fill)</li>
                    <li>3 Dominant Gestures, 3 Key Elements</li>
                    <li>Tujuan Pembelajaran, Silabus, Peserta</li>
                    <li>Durasi Hari (default: 1), Jenis Pelatihan (default: Online)</li>
                    <li>Metode 2, Metode 3, JPL 2, JPL 3</li>
                  </ul>
                </li>
                <li><strong>Field Wajib:</strong> Hanya 3 field yang WAJIB:
                  <ol>
                    <li><strong>Kode Pelatihan</strong> (untuk identifikasi unique)</li>
                    <li><strong>Judul/Nama Pelatihan</strong></li>
                    <li><strong>Sekolah</strong> (untuk lookup Akademi)</li>
                  </ol>
                </li>
                <li>Kode metode: mb_w, mb_ict, mb_sl, mb_c, mb_m, mb_pa, mb_lo, mb_b</li>
                <li>Sistem akan memberikan <strong>notifikasi per baris</strong> apakah data di-INSERT atau di-UPDATE</li>
              </ul>
            </div>
          </div>

          <?php if (!empty($debug)): ?>
            <div class="card shadow-sm mt-3">
              <div class="card-header bg-secondary text-white">
                <h6 class="mb-0">🔍 Debug Information</h6>
              </div>
              <div class="card-body">
                <h6>Detected Delimiter:</h6>
                <pre><?= htmlspecialchars($debug['detectedDelimiter'] ?? 'N/A') ?></pre>

                <h6>Parsed Header:</h6>
                <pre><?= htmlspecialchars(json_encode($debug['parsedHeader'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>

                <?php if (!empty($debug['sampleParsedRows'])): ?>
                  <h6>Sample Parsed Rows:</h6>
                  <pre><?= htmlspecialchars(json_encode($debug['sampleParsedRows'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
                <?php endif; ?>

                <?php if (!empty($debug['failed_rows'])): ?>
                  <h6>Failed Rows (<?= count($debug['failed_rows']) ?>):</h6>
                  <pre><?= htmlspecialchars(json_encode($debug['failed_rows'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
                <?php endif; ?>

                <?php if (!empty($debug['insert_exception'])): ?>
                  <h6>Insert Exceptions:</h6>
                  <pre><?= htmlspecialchars(json_encode($debug['insert_exception'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>

        <?php elseif ($page === 'view'): ?>
          <!-- VIEW DATA PAGE -->
          <div class="mb-3">
            <h5>📋 Data Learning Katalog</h5>
            <p class="text-muted">
              Total data: <strong><?= $total ?? 0 ?></strong> |
              Ditampilkan: <strong><?= count($data ?? []) ?></strong>
            </p>
          </div>

          <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
              <?php foreach ($errors as $err): ?>
                <div><?= htmlspecialchars($err) ?></div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <div class="table-responsive">
            <table class="table table-sm table-bordered table-hover">
              <thead class="thead-light">
                <tr>
                  <th rowspan="2" style="vertical-align: middle;">No</th>
                  <th rowspan="2" style="vertical-align: middle;">Nama Strategy</th>
                  <th rowspan="2" style="vertical-align: middle;">Kode Strategy</th>
                  <th rowspan="2" style="vertical-align: middle;">3 Dominant Gestures</th>
                  <th rowspan="2" style="vertical-align: middle;">3 Key Elements</th>
                  <th rowspan="2" style="vertical-align: middle;">Judul/Nama Pelatihan</th>
                  <th rowspan="2" style="vertical-align: middle;">Kode Pelatihan</th>
                  <th rowspan="2" style="vertical-align: middle;">Akademi</th>
                  <th rowspan="2" style="vertical-align: middle;">Sekolah</th>
                  <th rowspan="2" style="vertical-align: middle;">Deskripsi</th>
                  <th rowspan="2" style="vertical-align: middle;">Tujuan Pembelajaran</th>
                  <th rowspan="2" style="vertical-align: middle;">Silabus</th>
                  <th rowspan="2" style="vertical-align: middle;">Peserta</th>
                  <th rowspan="2" style="vertical-align: middle;">Durasi Hari</th>
                  <th rowspan="2" style="vertical-align: middle;">Jenis Pelatihan<br>(Online/Offline/Blended)</th>
                  <th rowspan="2" style="vertical-align: middle;">Metode Pelatihan<br>(Online/Offline)</th>
                  <th colspan="2" class="text-center">Metode Pelatihan 1<br>(wajib ada)</th>
                  <th colspan="2" class="text-center">Metode Pelatihan 2<br>(optional)</th>
                  <th colspan="2" class="text-center">Metode Pelatihan 3<br>(optional)</th>
                  <th rowspan="2" style="vertical-align: middle;">Harga Pelatihan</th>
                </tr>
                <tr>
                  <th class="text-center">metode</th>
                  <th class="text-center">JPL</th>
                  <th class="text-center">metode</th>
                  <th class="text-center">JPL</th>
                  <th class="text-center">metode</th>
                  <th class="text-center">JPL</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($data)): ?>
                  <tr>
                    <td colspan="23" class="text-center text-muted">
                      <p class="my-3">Belum ada data di database</p>
                      <a href="?page=upload" class="btn btn-primary btn-sm">Upload CSV Sekarang</a>
                    </td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($data as $idx => $row): ?>
                    <tr>
                      <td class="text-center"><?= $offset + $idx + 1 ?></td>
                      <td style="min-width: 200px;"><?= htmlspecialchars($row['strategy_nama'] ?? '-') ?></td>
                      <td style="min-width: 120px;"><?= htmlspecialchars($row['strategy_kode'] ?? '-') ?></td>
                      <td style="min-width: 100px;"><?= htmlspecialchars($row['kategori_gesture'] ?? '-') ?></td>
                      <td style="min-width: 100px;"><?= htmlspecialchars($row['kategori_key_element'] ?? '-') ?></td>
                      <td style="min-width: 250px;"><strong><?= htmlspecialchars($row['nama'] ?? '-') ?></strong></td>
                      <td style="min-width: 120px;"><strong><?= htmlspecialchars($row['kode'] ?? '-') ?></strong></td>
                      <td style="min-width: 150px;"><?= htmlspecialchars($row['akademi_nama'] ?? '-') ?></td>
                      <td style="min-width: 180px;"><?= htmlspecialchars($row['sekolah_nama'] ?? '-') ?></td>
                      <td style="min-width: 250px;" title="<?= htmlspecialchars($row['deskripsi'] ?? '') ?>">
                        <?= htmlspecialchars(substr($row['deskripsi'] ?? '-', 0, 100)) ?>
                        <?= strlen($row['deskripsi'] ?? '') > 100 ? '...' : '' ?>
                      </td>
                      <td style="min-width: 250px;" title="<?= htmlspecialchars($row['sasaran_pembelajaran'] ?? '') ?>">
                        <?= htmlspecialchars(substr($row['sasaran_pembelajaran'] ?? '-', 0, 100)) ?>
                        <?= strlen($row['sasaran_pembelajaran'] ?? '') > 100 ? '...' : '' ?>
                      </td>
                      <td style="min-width: 250px;" title="<?= htmlspecialchars($row['silabus'] ?? '') ?>">
                        <?= htmlspecialchars(substr($row['silabus'] ?? '-', 0, 100)) ?>
                        <?= strlen($row['silabus'] ?? '') > 100 ? '...' : '' ?>
                      </td>
                      <td style="min-width: 150px;"><?= htmlspecialchars($row['daftar_level_karyawan'] ?? '-') ?></td>
                      <td class="text-center"><?= htmlspecialchars($row['durasi_hari'] ?? '-') ?></td>
                      <td class="text-center"><?= htmlspecialchars($row['jenis_pelatihan'] ?? '-') ?></td>
                      <td class="text-center"><?= htmlspecialchars($row['metode'] ?? '-') ?></td>
                      <td class="text-center"><?= htmlspecialchars($row['metode1_kode'] ?? '-') ?></td>
                      <td class="text-center"><strong><?= htmlspecialchars($row['metode1_jpl'] ?? '0') ?></strong></td>
                      <td class="text-center"><?= htmlspecialchars($row['metode2_kode'] ?? '-') ?></td>
                      <td class="text-center"><?= htmlspecialchars($row['metode2_jpl'] ?? '0') ?></td>
                      <td class="text-center"><?= htmlspecialchars($row['metode3_kode'] ?? '-') ?></td>
                      <td class="text-center"><?= htmlspecialchars($row['metode3_jpl'] ?? '0') ?></td>
                      <td class="text-right" style="min-width: 120px;">
                        <?php if (!empty($row['harga'])): ?>
                          Rp <?= number_format($row['harga'], 0, ',', '.') ?>
                        <?php else: ?>
                          -
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <!-- Pagination -->
          <?php if ($total > $limit): ?>
            <nav>
              <ul class="pagination justify-content-center">
                <?php
                $totalPages = ceil($total / $limit);
                $currentPage = floor($offset / $limit) + 1;

                // Previous
                if ($currentPage > 1): ?>
                  <li class="page-item">
                    <a class="page-link" href="?page=view&offset=<?= ($currentPage - 2) * $limit ?>">«</a>
                  </li>
                  <?php endif;

                // Pages
                for ($p = 1; $p <= $totalPages; $p++):
                  if ($p == $currentPage): ?>
                    <li class="page-item active"><span class="page-link"><?= $p ?></span></li>
                  <?php elseif ($p == 1 || $p == $totalPages || abs($p - $currentPage) <= 2): ?>
                    <li class="page-item"><a class="page-link" href="?page=view&offset=<?= ($p - 1) * $limit ?>"><?= $p ?></a></li>
                  <?php elseif (abs($p - $currentPage) == 3): ?>
                    <li class="page-item disabled"><span class="page-link">...</span></li>
                  <?php endif;
                endfor;

                if ($currentPage < $totalPages): ?>
                  <li class="page-item">
                    <a class="page-link" href="?page=view&offset=<?= $currentPage * $limit ?>">»</a>
                  </li>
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