<?php
/**
 * Cron Job: รีเซ็ตข้อมูลรายวัน (แนะนำรันหลัง 15:00 น.)
 * สรุปยอดวันนี้ (pending -> absent) และสร้าง record ของวันพรุ่งนี้เตรียมไว้
 * รองรับทั้ง PostgreSQL และ MySQL
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/attendance_lifecycle.php';

$db = Database::connect();
$tomorrow = date('Y-m-d', strtotime('+1 day'));

$lifecycle = syncAttendanceLifecycle($db, true);
$prepared = ensureDateAttendanceRows($db, $tomorrow);

echo "[" . date('Y-m-d H:i:s') . "] Finalized absent={$lifecycle['marked_absent']}, prepared {$prepared} new records for tomorrow ({$tomorrow}).\n";
