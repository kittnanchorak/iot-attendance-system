<?php
/**
 * API: ตั้งค่าเวลาเข้าเรียน / มาสาย / ตัดขาดเรียน / รีเซ็ตวันถัดไป (Admin Only)
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_lifecycle.php';

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Admin permission required']);
    exit;
}

$db = Database::connect();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $lifecycle = syncAttendanceLifecycle($db);
    echo json_encode([
        'success'  => true,
        'schedule' => [
            'late_time'   => $lifecycle['late_time'],
            'absent_time' => $lifecycle['absent_time'],
            'reset_time'  => $lifecycle['reset_time'],
        ]
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?? $_POST;

$timePattern = '/^([01]\d|2[0-3]):([0-5]\d)$/';
$lateTime   = trim((string)($input['late_time'] ?? ''));
$absentTime = trim((string)($input['absent_time'] ?? ''));
$resetTime  = trim((string)($input['reset_time'] ?? ''));

if (!preg_match($timePattern, $lateTime) || !preg_match($timePattern, $absentTime) || !preg_match($timePattern, $resetTime)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'รูปแบบเวลาต้องเป็น HH:MM เช่น 09:00 และ 15:00']);
    exit;
}

if ($absentTime < $lateTime) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'เวลาตัดขาดเรียนต้องไม่เร็วกว่าเวลาเริ่มมาสาย']);
    exit;
}

if ($resetTime < $absentTime) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'เวลารีเซ็ตเตรียมวันถัดไปต้องไม่เร็วกว่าเวลาตัดขาดเรียน']);
    exit;
}

try {
    ensureAttendanceLifecycleSchema($db);
    upsertAttendanceSetting($db, 'late_time', $lateTime);
    upsertAttendanceSetting($db, 'absent_time', $absentTime);
    upsertAttendanceSetting($db, 'reset_time', $resetTime);

    $lifecycle = syncAttendanceLifecycle($db, true);

    echo json_encode([
        'success'  => true,
        'message'  => 'บันทึกการตั้งค่าเวลาเรียบร้อยแล้ว',
        'schedule' => [
            'late_time'   => $lifecycle['late_time'],
            'absent_time' => $lifecycle['absent_time'],
            'reset_time'  => $lifecycle['reset_time'],
        ]
    ]);
} catch (Throwable $e) {
    error_log('[Attendance Settings Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'ไม่สามารถบันทึกการตั้งค่าได้']);
}
