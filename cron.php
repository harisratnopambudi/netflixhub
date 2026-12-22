<?php
// Dijalankan cron sekali sehari: cadangkan database, lalu kirim pengingat (jatuh tempo hari ini s.d. lewat 5 hari).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
$db = db();
$dir = dataDir() . '/cadangan';
if (!is_dir($dir)) mkdir($dir, 0700);
$f = "$dir/hub-" . date('Y-m-d') . '.sqlite';
if (!file_exists($f)) { $db->exec('VACUUM INTO ' . $db->quote($f)); chmod($f, 0600); }
$all = glob("$dir/hub-*.sqlite"); sort($all);
foreach (array_slice($all, 0, -14) as $old) unlink($old);

if (setting($db, 'auto_reminder') !== '1') exit;
$q = $db->prepare("SELECT * FROM subscriptions s WHERE phone <> '' AND due_date BETWEEN ? AND ?
    AND NOT EXISTS(SELECT 1 FROM reminders r WHERE r.member_id = s.id AND r.sent_on = ?)");
$q->execute([date('Y-m-d', strtotime('-5 days')), date('Y-m-d'), date('Y-m-d')]);
foreach ($q->fetchAll() as $i => $m) {
    if ($i) sleep(2);
    $e = sendReminder($db, $m);
    if ($e !== null) error_log("netflixhub pengingat {$m['id']}: $e");
}
