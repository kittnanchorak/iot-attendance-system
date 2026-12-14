<?php
/**
 * API: Check-in จากเครื่อง IoT
 * Method: POST
 * Header: Authorization: Bearer <API_KEY>
 * Body: { "student_code": "032789" }
 */

header('Content-Type: application/json; charset=utf-8');

// ✅ จำกัด CORS เฉพาะ domain ของระบบ
$allowedOrigin = getenv('APP_ORIGIN') ?: 'https://iot-attendance-system-qj1j.onrender.com';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (empty($origin) || $origin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . ($origin ?: $allowedOrigin));
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_lifecycle.php';

// --- Validate method ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

// --- Parse input (รองรับทั้ง JSON Body และ Form POST) ---
$input = json_decode(file_get_contents('php://input'), true) ?? [];
$studentCode = $input['student_code'] ?? $_POST['student_code'] ?? '';

// --- Validate API Key (รับจาก Header หรือ Body ก็ได้) ---
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$apiKeyFromHeader = str_replace('Bearer ', '', $authHeader);
$apiKeyFromBody   = $input['api_key'] ?? $_POST['api_key'] ?? '';
$apiKey = !empty($apiKeyFromHeader) ? $apiKeyFromHeader : $apiKeyFromBody;

if (empty($apiKey)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'API key required']);
    exit;
}

try {
    $db = Database::connect();
    $stmt = $db->prepare('SELECT id FROM api_keys WHERE api_key = ? AND is_active = 1');
    $stmt->execute([$apiKey]);
    if (!$stmt->fetch()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid API key']);
        exit;
    }

    if (empty($studentCode)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'student_code is required']);
        exit;
    }

    // --- Sync schema, absent cutoff, and next-day preparation ---
    $lifecycle = syncAttendanceLifecycle($db);

    // --- Find student ---
    $stmt = $db->prepare('SELECT id, title, first_name, last_name, room FROM students WHERE student_code = ? AND is_active = 1');
    $stmt->execute([$studentCode]);
    $student = $stmt->fetch();

    if (!$student) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Student not found']);
        exit;
    }

    // --- Determine status by time (<= late_time = present, > late_time = late) ---
    $today = date('Y-m-d');
    $now   = date('H:i:s');
    $lateCutoff = $lifecycle['late_time'] . ':00';
    $newStatus  = ($now > $lateCutoff) ? 'late' : 'present';

    $existStmt = $db->prepare('SELECT id, status, check_in_time FROM attendance WHERE student_id = ? AND attendance_date = ? LIMIT 1');
    $existStmt->execute([$student['id'], $today]);
    $existing = $existStmt->fetch();

    if ($existing && in_array($existing['status'], ['present', 'late'], true)) {
        $finalStatus      = $existing['status'];
        $recordedTime     = $existing['check_in_time'] ?: $now;
        $alreadyCheckedIn = true;
    } else {
        if (defined('DB_DRIVER') && DB_DRIVER === 'pgsql') {
            $stmt = $db->prepare(
                "INSERT INTO attendance (student_id, attendance_date, check_in_time, status)
                 VALUES (?, ?, ?, ?)
                 ON CONFLICT (student_id, attendance_date)
                 DO UPDATE SET check_in_time = EXCLUDED.check_in_time, status = EXCLUDED.status, updated_at = NOW()"
            );
        } else {
            $stmt = $db->prepare(
                "INSERT INTO attendance (student_id, attendance_date, check_in_time, status)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE check_in_time = VALUES(check_in_time), status = VALUES(status), updated_at = NOW()"
            );
        }
        $stmt->execute([$student['id'], $today, $now, $newStatus]);

        $finalStatus      = $newStatus;
        $recordedTime     = $now;
        $alreadyCheckedIn = false;
    }

    $fullName    = $student['title'] . $student['first_name'] . ' ' . $student['last_name'];
    $displayTime = substr($recordedTime, 0, 5);
    $isLate      = ($finalStatus === 'late');

    if ($alreadyCheckedIn) {
        http_response_code(409);
        $statusText = $isLate ? ' (มาสาย)' : '';
        $message = "{$fullName} เคยเช็คอิน{$statusText}ไปแล้ว เวลา {$displayTime} น.";
    } else {
        $message = $isLate
            ? "{$fullName} มาสาย เวลา {$displayTime} น."
            : "{$fullName} เข้าเรียนแล้ว เวลา {$displayTime} น.";
    }

    echo json_encode([
        'success'            => !$alreadyCheckedIn,
        'status'             => $finalStatus,
        'is_late'            => $isLate,
        'already_checked_in' => $alreadyCheckedIn,
        'student_name'       => $fullName,
        'room'               => $student['room'],
        'time'               => $displayTime,
        'message'            => $message
    ]);
} catch (Throwable $e) {
    error_log('[Checkin API Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error while processing check-in']);
}
