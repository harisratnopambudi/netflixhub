<?php
// Fungsi bersama untuk api.php dan cron.php.
declare(strict_types=1);
date_default_timezone_set('Asia/Jakarta');

const GOOGLE_CLIENT_ID = '635273386003-con6sdasoubhhhqq684uc4g606aqmh3f.apps.googleusercontent.com';

// Folder data berada di luar folder publik situs.
function dataDir(): string {
    $d = getenv('NHUB_DATA') ?: (dirname(__DIR__) . '/netflixhub-data');
    if (!is_dir($d) && !mkdir($d, 0700, true)) throw new RuntimeException('Folder data tidak bisa dibuat');
    return $d;
}

function db(): PDO {
    static $db = null;
    if ($db) return $db;
    $file = dataDir() . '/hub.sqlite';
    $new = !file_exists($file);
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    if ($new) chmod($file, 0600);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('CREATE TABLE IF NOT EXISTS subscriptions(id TEXT PRIMARY KEY, email TEXT NOT NULL, profile_name TEXT, phone TEXT, pin TEXT,
        due_date TEXT NOT NULL, notes TEXT, profile_type TEXT NOT NULL, slot_number TEXT, is_slot_owner INTEGER NOT NULL DEFAULT 1, price INTEGER, updated_at TEXT);
        CREATE TABLE IF NOT EXISTS account_payments(email TEXT PRIMARY KEY, paid_at TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS admins(email TEXT PRIMARY KEY);
        CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS reminders(member_id TEXT, sent_on TEXT, PRIMARY KEY(member_id, sent_on))');
    // Admin pertama dibaca sekali dari admin-awal.txt di folder data.
    $seed = dataDir() . '/admin-awal.txt';
    if (is_file($seed) && !(int)$db->query('SELECT COUNT(*) FROM admins')->fetchColumn())
        foreach (file($seed, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $e)
            if (filter_var(trim($e), FILTER_VALIDATE_EMAIL)) $db->prepare('INSERT OR IGNORE INTO admins VALUES(?)')->execute([strtolower(trim($e))]);
    return $db;
}

function setting(PDO $db, string $k): string {
    $q = $db->prepare('SELECT v FROM settings WHERE k = ?'); $q->execute([$k]);
    return (string)($q->fetchColumn() ?: '');
}
function setSetting(PDO $db, string $k, string $v): void {
    $db->prepare('INSERT INTO settings VALUES(?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
}
function isAdmin(PDO $db, string $email): bool {
    $q = $db->prepare('SELECT 1 FROM admins WHERE email = ?'); $q->execute([strtolower($email)]);
    return (bool)$q->fetchColumn();
}
function member(PDO $db, string $id): ?array {
    $q = $db->prepare('SELECT * FROM subscriptions WHERE id = ?'); $q->execute([$id]);
    return $q->fetch() ?: null;
}
function isDate(string $d): bool {
    return (bool)preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}
// Tambah 1 bulan; 31 Jan menjadi 28/29 Feb, bukan 3 Maret.
function addMonth(string $d): string {
    [$y, $m, $day] = array_map('intval', explode('-', $d));
    if (++$m > 12) { $m = 1; $y++; }
    return sprintf('%04d-%02d-%02d', $y, $m, min($day, (int)date('t', mktime(12, 0, 0, $m, 1, $y))));
}

function http(string $url, array $opt = []): array {
    $c = curl_init($url);
    curl_setopt_array($c, $opt + [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 45]);
    $body = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    return [$code, is_string($body) ? $body : ''];
}

// Token diperiksa oleh Google sendiri, lalu dicek penerbit, tujuan, dan masa berlakunya.
function verifyGoogle(string $jwt): ?string {
    if ($jwt === '' || strlen($jwt) > 4096) return null;
    [$code, $body] = http('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($jwt));
    return $code === 200 ? claimsEmail(json_decode($body, true)) : null;
}
function claimsEmail($p): ?string {
    if (!is_array($p) || ($p['aud'] ?? '') !== GOOGLE_CLIENT_ID) return null;
    if (!in_array($p['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) return null;
    if ((int)($p['exp'] ?? 0) < time() || !in_array($p['email_verified'] ?? false, [true, 'true'], true)) return null;
    return strtolower((string)($p['email'] ?? '')) ?: null;
}

function cleanMember(array $in): array {
    $s = fn(string $k, int $n) => mb_substr(trim((string)($in[$k] ?? '')), 0, $n);
    $m = ['id' => $s('id', 80), 'email' => $s('email', 200), 'profile_name' => $s('name', 100), 'phone' => $s('phone', 30), 'pin' => $s('pin', 10),
        'due_date' => $s('dueDate', 10), 'notes' => $s('notes', 1000), 'profile_type' => $s('profileType', 10) === 'sharing' ? 'sharing' : 'private',
        'slot_number' => $s('slotNumber', 10), 'is_slot_owner' => in_array($in['isSlotOwner'] ?? 'true', [false, 'false', 'FALSE', 0, '0'], true) ? 0 : 1,
        'price' => (int)($in['price'] ?? 0) ?: null, 'updated_at' => date('c')];
    if (!preg_match('/^[\w-]+$/', $m['id'])) throw new InvalidArgumentException('ID tidak valid');
    if (!filter_var($m['email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Email tidak valid');
    if (!isDate($m['due_date'])) throw new InvalidArgumentException('Tanggal jatuh tempo tidak valid');
    return $m;
}
function insertMember(PDO $db, array $m, bool $ignore = false): bool {
    $q = $db->prepare('INSERT ' . ($ignore ? 'OR IGNORE ' : '') . 'INTO subscriptions(' . implode(',', array_keys($m)) . ') VALUES(:' . implode(',:', array_keys($m)) . ')');
    $q->execute($m);
    return $q->rowCount() > 0;
}
function updateMember(PDO $db, array $m): bool {
    $set = implode(',', array_map(fn($k) => "$k = :$k", array_diff(array_keys($m), ['id'])));
    $q = $db->prepare("UPDATE subscriptions SET $set WHERE id = :id"); $q->execute($m);
    return $q->rowCount() > 0;
}
function toClient(array $r): array {
    return ['id' => $r['id'], 'email' => $r['email'], 'profileName' => $r['profile_name'], 'phone' => $r['phone'], 'pin' => $r['pin'], 'dueDate' => $r['due_date'],
        'notes' => $r['notes'], 'profileType' => $r['profile_type'], 'slotNumber' => $r['slot_number'], 'isSlotOwner' => $r['is_slot_owner'] ? 'true' : 'false',
        'price' => $r['price'], 'lastReminder' => $r['last_reminder'] ?? null];
}

// Impor dari spreadsheet lama. Aman diulang: member yang sudah ada tidak ditimpa.
function sheetDate($v): string {
    $v = trim((string)$v);
    if (isDate($v)) return $v;
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    $t = strtotime($v);
    return $t ? date('Y-m-d', $t) : '';
}
function importSheet(PDO $db): array {
    $src = dataDir() . '/sumber-lama.txt';
    $url = is_file($src) ? trim((string)file_get_contents($src)) : '';
    if ($url === '') throw new InvalidArgumentException('Alamat sumber lama belum diatur');
    [$code, $body] = http($url . '?action=getSubscriptions');
    $j = json_decode($body, true);
    if ($code !== 200 || empty($j['success']) || !is_array($j['data'] ?? null)) throw new InvalidArgumentException('Data lama tidak bisa dibaca');
    return importRows($db, $j['data']) + ['password' => importPassword($db, $url)];
}
function importPassword(PDO $db, string $url): bool {
    if (setting($db, 'netflix_password') !== '') return true;
    $c = json_decode(http($url . '?action=getConfig')[1], true);
    if (empty($c['netflixPassword'])) return false;
    setSetting($db, 'netflix_password', (string)$c['netflixPassword']);
    return true;
}
function importRows(PDO $db, array $rows): array {
    $r = ['total' => count($rows), 'added' => 0, 'existing' => 0, 'failed' => []];
    $db->beginTransaction();
    foreach ($rows as $x) {
        try {
            $x['name'] = $x['profileName'] ?? $x['name'] ?? '';
            $x['dueDate'] = sheetDate($x['dueDate'] ?? '');
            insertMember($db, cleanMember($x), true) ? $r['added']++ : $r['existing']++;
        } catch (InvalidArgumentException $e) { $r['failed'][] = ($x['name'] ?: '(tanpa nama)') . ': ' . $e->getMessage(); }
    }
    $db->commit();
    return $r;
}

function reminderText(array $m, string $today): string {
    $bulan = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    [$y, $mo, $d] = array_map('intval', explode('-', $m['due_date']));
    $n = (int)(new DateTime($today))->diff(new DateTime($m['due_date']))->format('%r%a');
    $s = $n < 0 ? '*SUDAH LEWAT ' . -$n . ' HARI*' : ($n === 0 ? '*JATUH TEMPO HARI INI*' : "Jatuh tempo *$n hari lagi*");
    return 'Halo Kak *' . ($m['profile_name'] ?: 'Pelanggan') . "*\n\n$s\n\nIni pengingat bahwa langganan Netflix Anda berakhir pada:\n*$d {$bulan[$mo - 1]} $y*\n\n"
        . "Mohon segera lakukan perpanjangan agar akun tetap aktif dan tidak terputus.\n\nPembayaran bisa dilakukan melalui:\n- Transfer Bank\n- QRIS\n- E-wallet (OVO, GoPay, Dana)\n\n"
        . "Jika sudah bayar, abaikan pesan ini.\nTerima kasih.\n\n_Netflix Access Hub_";
}
// Mengembalikan null bila terkirim, atau pesan galat.
function sendReminder(PDO $db, array $m): ?string {
    $token = setting($db, 'fonnte_token');
    if ($token === '') return 'Token Fonnte belum diisi di Pengaturan';
    $phone = preg_replace('/\D/', '', (string)$m['phone']);
    if ($phone === '') return 'Nomor WhatsApp belum diisi';
    if ($phone[0] === '0') $phone = '62' . substr($phone, 1);
    elseif (strncmp($phone, '62', 2) !== 0) $phone = '62' . $phone;
    [$code, $body] = http(getenv('NHUB_FONNTE') ?: 'https://api.fonnte.com/send', [CURLOPT_POST => true, CURLOPT_HTTPHEADER => ["Authorization: $token"],
        CURLOPT_POSTFIELDS => ['target' => $phone, 'message' => reminderText($m, date('Y-m-d'))]]);
    $j = json_decode($body, true);
    if ($code !== 200 || empty($j['status'])) return 'Fonnte: ' . (is_string($j['reason'] ?? null) ? $j['reason'] : "gagal ($code)");
    $db->prepare('INSERT OR IGNORE INTO reminders VALUES(?, ?)')->execute([$m['id'], date('Y-m-d')]);
    return null;
}
