<?php
/**
 * Cron Job: ตัดขาดเรียนอัตโนมัติ (แนะนำรันหลัง 15:00 น.)
 * Command: php /path/to/cron_absent.php
 * รองรับทั้ง PostgreSQL และ MySQL
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/attendance_lifecycle.php';

$db = Database::connect();
$result = syncAttendanceLifecycle($db, true);

echo "[" . date('Y-m-d H:i:s') . "] Marked {$result['marked_absent']} students as absent (cutoff {$result['absent_time']}).\n";
