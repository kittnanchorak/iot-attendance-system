<?php
/**
 * API: ดึงสถิติ Dashboard
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_lifecycle.php';

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false]);
    exit;
}
session_write_close();

$db = Database::connect();
$lifecycle = syncAttendanceLifecycle($db);
$today = $lifecycle['today'];

// Stats
$stmt = $db->prepare(
    "SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) AS present_count,
        SUM(CASE WHEN a.status = 'late'    THEN 1 ELSE 0 END) AS late_count,
        SUM(CASE WHEN a.status = 'absent'  THEN 1 ELSE 0 END) AS absent_count,
        SUM(CASE WHEN a.status = 'pending' THEN 1 ELSE 0 END) AS pending_count
     FROM attendance a
     JOIN students s ON s.id = a.student_id
     WHERE a.attendance_date = ? AND s.is_active = 1"
);
$stmt->execute([$today]);
$stats = $stmt->fetch();

$total    = (int) $stats['total'];
$present  = (int) $stats['present_count'];
$late     = (int) $stats['late_count'];
$absent   = (int) $stats['absent_count'];
$pending  = (int) $stats['pending_count'];
$attended = $present + $late;
$pct      = $total > 0 ? round(($attended / $total) * 100, 1) : 0;

// Recent check-ins (both on-time and late)
$stmt = $db->prepare(
    "SELECT s.title, s.first_name, s.last_name, s.room, a.check_in_time, a.status
     FROM attendance a
     JOIN students s ON s.id = a.student_id
     WHERE a.attendance_date = ? AND a.status IN ('present', 'late')
     ORDER BY a.check_in_time DESC
     LIMIT 10"
);
$stmt->execute([$today]);
$recent = $stmt->fetchAll();

// Weekly trend (last 7 days)
$sixDaysAgo = date('Y-m-d', strtotime('-6 days'));
$stmt = $db->prepare(
    "SELECT a.attendance_date,
            SUM(CASE WHEN a.status IN ('present', 'late') THEN 1 ELSE 0 END) AS present_count,
            SUM(CASE WHEN a.status = 'late' THEN 1 ELSE 0 END) AS late_count,
            COUNT(*) AS total
     FROM attendance a
     JOIN students s ON s.id = a.student_id AND s.is_active = 1
     WHERE a.attendance_date >= ?
     GROUP BY a.attendance_date
     ORDER BY a.attendance_date ASC"
);
$stmt->execute([$sixDaysAgo]);
$weekly = $stmt->fetchAll();

// Room stats
$stmt = $db->prepare(
    "SELECT s.room,
            COUNT(*) AS total,
            SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) AS on_time_count,
            SUM(CASE WHEN a.status = 'late' THEN 1 ELSE 0 END) AS late_count,
            SUM(CASE WHEN a.status IN ('present', 'late') THEN 1 ELSE 0 END) AS present_count
     FROM attendance a
     JOIN students s ON s.id = a.student_id
     WHERE a.attendance_date = ? AND s.is_active = 1
     GROUP BY s.room ORDER BY s.room"
);
$stmt->execute([$today]);
$rooms = $stmt->fetchAll();

echo json_encode([
    'success'  => true,
    'stats'    => compact('total', 'present', 'late', 'absent', 'pending', 'attended', 'pct'),
    'recent'   => $recent,
    'weekly'   => $weekly,
    'rooms'    => $rooms,
    'schedule' => [
        'late_time'       => $lifecycle['late_time'],
        'absent_time'     => $lifecycle['absent_time'],
        'reset_time'      => $lifecycle['reset_time'],
        'is_late_period'  => $lifecycle['is_late_period'],
        'is_after_absent' => $lifecycle['is_after_absent'],
        'is_after_reset'  => $lifecycle['is_after_reset'],
    ]
]);
