<?php
/**
 * API: จัดการข้อมูลนักศึกษา (CRUD - Admin Only)
 * POST body: {action:"add",    ...fields}
 * POST body: {action:"edit",   id:N, ...fields}
 * POST body: {action:"delete", id:N}
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_lifecycle.php';

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'กรุณาเข้าสู่ระบบใหม่']);
    exit;
}

if (!isAdmin()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'เฉพาะผู้ดูแลระบบ (Admin) เท่านั้น']);
    exit;
}

$db = Database::connect();
$input = json_decode(file_get_contents('php://input'), true) ?? [];
$action = $input['action'] ?? '';

/**
 * Validate student input shared across add & edit.
 */
function validateStudentFields(array $input): array
{
    $title      = trim((string)($input['title'] ?? ''));
    $first_name = trim((string)($input['first_name'] ?? ''));
    $last_name  = trim((string)($input['last_name'] ?? ''));
    $room       = trim((string)($input['room'] ?? ''));
    $id_full    = trim((string)($input['student_id_full'] ?? ''));
    $code       = trim((string)($input['student_code'] ?? ''));

    if (!$title || !$first_name || !$last_name || !$room || !$id_full || !$code) {
        return ['error' => 'กรุณากรอกข้อมูลให้ครบ'];
    }
    if (strlen($code) !== 6 || !ctype_digit($code)) {
        return ['error' => 'รหัส 6 หลักต้องเป็นตัวเลข 6 หลักเท่านั้น'];
    }

    return compact('title', 'first_name', 'last_name', 'room', 'id_full', 'code');
}

// ---------- ADD ----------
if ($action === 'add') {
    $fields = validateStudentFields($input);
    if (isset($fields['error'])) {
        echo json_encode(['success' => false, 'message' => $fields['error']]);
        exit;
    }

    try {
        $stmt = $db->prepare(
            "INSERT INTO students (student_id_full, student_code, title, first_name, last_name, room)
             VALUES (?,?,?,?,?,?)"
        );
        $stmt->execute([
            $fields['id_full'],
            $fields['code'],
            $fields['title'],
            $fields['first_name'],
            $fields['last_name'],
            $fields['room']
        ]);

        // Ensure the newly added student shows up immediately in today's attendance
        syncAttendanceLifecycle($db, true);

        echo json_encode(['success' => true, 'message' => 'เพิ่มนักศึกษาสำเร็จ']);
    } catch (PDOException $e) {
        $sqlState = $e->getCode();
        if ($sqlState === '23505' || $sqlState === '23000') {
            echo json_encode(['success' => false, 'message' => 'รหัส 6 หลักซ้ำในระบบ กรุณาตรวจสอบ']);
        } else {
            error_log('[Students Add Error] ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการเพิ่มนักศึกษา']);
        }
    }
    exit;
}

// ---------- EDIT ----------
if ($action === 'edit') {
    $id = intval($input['id'] ?? 0);
    $is_active = intval($input['is_active'] ?? 1) ? 1 : 0;
    if (!$id) {
        echo json_encode(['success' => false, 'message' => 'ไม่พบรหัสรายการนักศึกษา']);
        exit;
    }

    $fields = validateStudentFields($input);
    if (isset($fields['error'])) {
        echo json_encode(['success' => false, 'message' => $fields['error']]);
        exit;
    }

    try {
        $stmt = $db->prepare(
            "UPDATE students
             SET student_id_full=?, student_code=?, title=?, first_name=?, last_name=?, room=?, is_active=?
             WHERE id=?"
        );
        $stmt->execute([
            $fields['id_full'],
            $fields['code'],
            $fields['title'],
            $fields['first_name'],
            $fields['last_name'],
            $fields['room'],
            $is_active,
            $id
        ]);

        if ($is_active === 1) {
            ensureDateAttendanceRows($db, date('Y-m-d'));
        }

        echo json_encode(['success' => true, 'message' => 'แก้ไขข้อมูลสำเร็จ']);
    } catch (PDOException $e) {
        $sqlState = $e->getCode();
        if ($sqlState === '23505' || $sqlState === '23000') {
            echo json_encode(['success' => false, 'message' => 'รหัส 6 หลักซ้ำในระบบ']);
        } else {
            error_log('[Students Edit Error] ' . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการแก้ไขข้อมูล']);
        }
    }
    exit;
}

// ---------- DELETE ----------
if ($action === 'delete') {
    $id = intval($input['id'] ?? 0);
    if (!$id) {
        echo json_encode(['success' => false, 'message' => 'ไม่พบ ID']);
        exit;
    }

    try {
        $stmt = $db->prepare("DELETE FROM students WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            echo json_encode(['success' => false, 'message' => 'ไม่พบข้อมูลนักศึกษานี้แล้ว']);
            exit;
        }
        echo json_encode(['success' => true, 'message' => 'ลบนักศึกษาสำเร็จ']);
    } catch (PDOException $e) {
        error_log('[Students Delete Error] ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถลบข้อมูลนักศึกษาได้ (อาจมีข้อมูลอ้างอิงในระบบ)']);
    }
    exit;
}

echo json_encode(['success' => false, 'message' => 'action ไม่ถูกต้อง']);
