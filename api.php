<?php
// API Netflix Access Hub. Data disimpan di SQLite, di luar folder publik.
declare(strict_types=1);
require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function fail(string $m, int $code = 400): void { out(['success' => false, 'error' => $m], $code); }

$https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('nhub');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
ini_set('session.use_strict_mode', '1');
session_start();

// Semua permintaan harus POST JSON. Situs lain tidak bisa mengirim ini tanpa izin CORS.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Metode tidak didukung', 405);
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('Format tidak didukung', 415);
$in = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($in)) fail('Data tidak valid');
$action = (string)($in['action'] ?? '');

try {
    $db = db();

    if ($action === 'login') {
        $email = verifyGoogle((string)($in['credential'] ?? ''));
        if (!$email) fail('Login Google tidak valid', 401);
        if (!isAdmin($db, $email)) fail("Akses ditolak: $email tidak terdaftar sebagai admin", 403);
        session_regenerate_id(true);
        $_SESSION['email'] = $email;
        out(['success' => true, 'email' => $email]);
    }
    if ($action === 'logout') { $_SESSION = []; session_destroy(); out(['success' => true]); }

    // Di bawah ini wajib login, dan izin dicek ulang setiap permintaan.
    $me = $_SESSION['email'] ?? '';
    if ($me === '' || !isAdmin($db, $me)) fail('Silakan login', 401);
    session_write_close();

    switch ($action) {
        case 'me':
            out(['success' => true, 'email' => $me]);

        case 'getConfig':
            out(['success' => true, 'netflixPassword' => setting($db, 'netflix_password'),
                'fonnteReady' => setting($db, 'fonnte_token') !== '', 'autoReminder' => setting($db, 'auto_reminder') === '1',
                'members' => (int)$db->query('SELECT COUNT(*) FROM subscriptions')->fetchColumn()]);

        case 'saveConfig':
            foreach (['netflixPassword' => 'netflix_password', 'fonnteToken' => 'fonnte_token'] as $k => $col)
                if (isset($in[$k]) && trim((string)$in[$k]) !== '') setSetting($db, $col, trim((string)$in[$k]));
            if (isset($in['autoReminder'])) {
                if ($in['autoReminder'] && setting($db, 'fonnte_token') === '') fail('Isi token Fonnte dulu');
                setSetting($db, 'auto_reminder', $in['autoReminder'] ? '1' : '0');
            }
            out(['success' => true]);

        case 'getSubscriptions':
            $pay = $db->query('SELECT email, paid_at FROM account_payments')->fetchAll(PDO::FETCH_KEY_PAIR);
            out(['success' => true, 'data' => array_map('toClient', $db->query(
                'SELECT s.*, (SELECT MAX(sent_on) FROM reminders r WHERE r.member_id = s.id) AS last_reminder FROM subscriptions s')->fetchAll()),
                'accountPayments' => (object)$pay]);

        case 'addSubscription':
        case 'updateSubscription':
            $m = cleanMember($in);
            if ($action === 'addSubscription') insertMember($db, $m);
            elseif (!updateMember($db, $m)) fail('Member tidak ditemukan', 404);
            out(['success' => true]);

        case 'deleteSubscription':
            $q = $db->prepare('DELETE FROM subscriptions WHERE id = ?');
            $q->execute([(string)($in['id'] ?? '')]);
            $q->rowCount() ? out(['success' => true]) : fail('Member tidak ditemukan', 404);

        case 'markAsPaid':
            $m = member($db, (string)($in['id'] ?? ''));
            if (!$m) fail('Member tidak ditemukan', 404);
            $new = addMonth($m['due_date']);
            $db->prepare('UPDATE subscriptions SET due_date = ?, updated_at = ? WHERE id = ?')->execute([$new, date('c'), $m['id']]);
            out(['success' => true, 'newDueDate' => $new]);

        case 'saveAccountPayment':
            if (!filter_var($in['email'] ?? '', FILTER_VALIDATE_EMAIL) || !isDate((string)($in['date'] ?? ''))) fail('Data tidak valid');
            $db->prepare('INSERT INTO account_payments(email, paid_at) VALUES(?, ?) ON CONFLICT(email) DO UPDATE SET paid_at = excluded.paid_at')
                ->execute([$in['email'], $in['date']]);
            out(['success' => true]);

        case 'sendWhatsAppReminder':
            $m = member($db, (string)($in['id'] ?? ''));
            if (!$m) fail('Member tidak ditemukan', 404);
            $err = sendReminder($db, $m);
            $err === null ? out(['success' => true]) : fail($err, 502);

        case 'getAdmins':
            out(['success' => true, 'emails' => $db->query('SELECT email FROM admins ORDER BY email')->fetchAll(PDO::FETCH_COLUMN)]);

        case 'addAdmin':
            $e = strtolower(trim((string)($in['email'] ?? '')));
            if (!filter_var($e, FILTER_VALIDATE_EMAIL)) fail('Email tidak valid');
            $db->prepare('INSERT OR IGNORE INTO admins(email) VALUES(?)')->execute([$e]);
            out(['success' => true, 'message' => 'Email berhasil ditambahkan']);

        case 'removeAdmin':
            $e = strtolower(trim((string)($in['email'] ?? '')));
            if ($e === $me) fail('Tidak bisa menghapus email Anda sendiri');
            $db->prepare('DELETE FROM admins WHERE email = ?')->execute([$e]);
            out(['success' => true, 'message' => 'Email dihapus']);

        case 'importSheet':
            out(['success' => true] + importSheet($db));

        default:
            fail('Aksi tidak dikenal', 404);
    }
} catch (InvalidArgumentException $e) {
    fail($e->getMessage());
} catch (Throwable $e) {
    error_log('netflixhub: ' . $e->getMessage());
    fail('Terjadi kesalahan di server', 500);
}
