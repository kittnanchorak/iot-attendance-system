<?php
/**
 * Attendance Lifecycle Helper (PostgreSQL & MySQL compatible)
 *
 * Manages:
 * - One-time safe schema migration for 'late' status and default schedule settings
 * - Auto-creation of daily 'pending' attendance rows
 * - Auto-marking past days and post-cutoff 'pending' rows as 'absent'
 * - Auto-preparing tomorrow's 'pending' rows after reset_time (15:00)
 */

/**
 * Insert or update a single setting key safely across pgsql & mysql.
 */
function upsertAttendanceSetting(PDO $db, string $key, string $value): void
{
    if (defined('DB_DRIVER') && DB_DRIVER === 'pgsql') {
        $stmt = $db->prepare(
            "INSERT INTO settings (setting_key, setting_value)
             VALUES (?, ?)
             ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value"
        );
    } else {
        $stmt = $db->prepare(
            "INSERT INTO settings (setting_key, setting_value)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
    }
    $stmt->execute([$key, $value]);
}

/**
 * Insert a setting key only if it does not exist yet.
 */
function insertAttendanceSettingIfMissing(PDO $db, string $key, string $value): void
{
    if (defined('DB_DRIVER') && DB_DRIVER === 'pgsql') {
        $stmt = $db->prepare(
            "INSERT INTO settings (setting_key, setting_value)
             VALUES (?, ?)
             ON CONFLICT (setting_key) DO NOTHING"
        );
    } else {
        $stmt = $db->prepare(
            "INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)"
        );
    }
    $stmt->execute([$key, $value]);
}

/**
 * Normalize HH:MM input to valid HH:MM format.
 */
function normalizeTimeHHMM(?string $timeStr, string $fallback): string
{
    $timeStr = trim((string)$timeStr);
    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $timeStr, $m)) {
        return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
    }
    return $fallback;
}

/**
 * Fetch relevant attendance settings in a single query.
 */
function loadAttendanceSettingsMap(PDO $db): array
{
    $keys = [
        'late_time',
        'absent_time',
        'reset_time',
        'attendance_v2_migrated',
        'last_lifecycle_sync_at',
        'last_absent_sync_date',
        'last_reset_sync_date',
    ];
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $stmt = $db->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ({$placeholders})");
    $stmt->execute($keys);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[$row['setting_key']] = $row['setting_value'];
    }
    return $map;
}

/**
 * Ensure attendance.status allows 'late' and default settings exist.
 * Runs DDL once, then skips via 'attendance_v2_migrated' flag.
 */
function ensureAttendanceLifecycleSchema(PDO $db, ?array &$settingsMap = null): void
{
    static $checkedInRequest = false;
    if ($checkedInRequest) {
        return;
    }
    $checkedInRequest = true;

    if ($settingsMap === null) {
        $settingsMap = loadAttendanceSettingsMap($db);
    }

    if (($settingsMap['attendance_v2_migrated'] ?? '') === '1') {
        return;
    }

    try {
        if (defined('DB_DRIVER') && DB_DRIVER === 'pgsql') {
            $constraints = $db->query(
                "SELECT conname, pg_get_constraintdef(oid) AS def
                 FROM pg_constraint
                 WHERE conrelid = 'attendance'::regclass AND contype = 'c'"
            )->fetchAll();

            $hasLateConstraint = false;
            foreach ($constraints as $c) {
                if (stripos($c['def'], 'status') !== false) {
                    if (stripos($c['def'], "'late'") !== false) {
                        $hasLateConstraint = true;
                    } else {
                        $safeName = str_replace('"', '""', $c['conname']);
                        $db->exec("ALTER TABLE attendance DROP CONSTRAINT \"{$safeName}\"");
                    }
                }
            }
            if (!$hasLateConstraint) {
                $db->exec(
                    "ALTER TABLE attendance
                     ADD CONSTRAINT attendance_status_check
                     CHECK (status IN ('present', 'absent', 'late', 'pending'))"
                );
            }
        } else {
            $col = $db->query("SHOW COLUMNS FROM `attendance` LIKE 'status'")->fetch();
            if ($col && stripos($col['Type'], "'late'") === false) {
                $db->exec(
                    "ALTER TABLE `attendance`
                     MODIFY COLUMN `status` ENUM('present', 'absent', 'late', 'pending') NOT NULL DEFAULT 'pending'"
                );
            }
        }

        // Seed or migrate old template defaults without clobbering custom user times
        insertAttendanceSettingIfMissing($db, 'late_time', '09:00');
        if (!isset($settingsMap['absent_time']) || $settingsMap['absent_time'] === '08:30') {
            upsertAttendanceSetting($db, 'absent_time', '15:00');
            $settingsMap['absent_time'] = '15:00';
        }
        if (!isset($settingsMap['reset_time']) || $settingsMap['reset_time'] === '16:00') {
            upsertAttendanceSetting($db, 'reset_time', '15:00');
            $settingsMap['reset_time'] = '15:00';
        }
        if (!isset($settingsMap['late_time'])) {
            $settingsMap['late_time'] = '09:00';
        }

        upsertAttendanceSetting($db, 'attendance_v2_migrated', '1');
        $settingsMap['attendance_v2_migrated'] = '1';
    } catch (Throwable $e) {
        error_log('[Attendance Lifecycle Schema Warning] ' . $e->getMessage());
    }
}

/**
 * Get normalized schedule settings.
 */
function getAttendanceScheduleSettings(PDO $db, ?array $settingsMap = null): array
{
    if ($settingsMap === null) {
        $settingsMap = loadAttendanceSettingsMap($db);
    }

    return [
        'late_time'   => normalizeTimeHHMM($settingsMap['late_time'] ?? null, '09:00'),
        'absent_time' => normalizeTimeHHMM($settingsMap['absent_time'] ?? null, '15:00'),
        'reset_time'  => normalizeTimeHHMM($settingsMap['reset_time'] ?? null, '15:00'),
    ];
}

/**
 * Ensure all active students have an attendance row (default 'pending') for the given date.
 */
function ensureDateAttendanceRows(PDO $db, string $date): int
{
    if (defined('DB_DRIVER') && DB_DRIVER === 'pgsql') {
        $stmt = $db->prepare(
            "INSERT INTO attendance (student_id, attendance_date, status)
             SELECT id, ?, 'pending' FROM students WHERE is_active = 1
             ON CONFLICT (student_id, attendance_date) DO NOTHING"
        );
    } else {
        $stmt = $db->prepare(
            "INSERT IGNORE INTO attendance (student_id, attendance_date, status)
             SELECT id, ?, 'pending' FROM students WHERE is_active = 1"
        );
    }
    $stmt->execute([$date]);
    return $stmt->rowCount();
}

/**
 * Synchronize daily attendance lifecycle:
 * 1. Ensure schema & default settings are ready
 * 2. Ensure today's active students have records
 * 3. Close any past dates still left as 'pending' -> 'absent'
 * 4. After absent_time, mark today's remaining 'pending' -> 'absent'
 * 5. After reset_time, pre-create tomorrow's 'pending' rows
 */
function syncAttendanceLifecycle(PDO $db, bool $force = false): array
{
    static $syncedThisRequest = false;

    $settingsMap = loadAttendanceSettingsMap($db);
    ensureAttendanceLifecycleSchema($db, $settingsMap);
    $schedule = getAttendanceScheduleSettings($db, $settingsMap);

    $today    = date('Y-m-d');
    $nowTime  = date('H:i:s');
    $nowStamp = time();
    $tomorrow = date('Y-m-d', strtotime('+1 day'));

    $lateTimeSec   = $schedule['late_time'] . ':00';
    $absentTimeSec = $schedule['absent_time'] . ':00';
    $resetTimeSec  = $schedule['reset_time'] . ':00';

    $isAfterAbsent = ($nowTime >= $absentTimeSec);
    $isAfterReset  = ($nowTime >= $resetTimeSec);

    if ($syncedThisRequest && !$force) {
        return array_merge($schedule, [
            'today'           => $today,
            'tomorrow'        => $tomorrow,
            'now_time'        => $nowTime,
            'is_late_period'  => ($nowTime > $lateTimeSec),
            'is_after_absent' => $isAfterAbsent,
            'is_after_reset'  => $isAfterReset,
            'marked_absent'   => 0,
            'prepared_next'   => 0,
        ]);
    }
    $syncedThisRequest = true;

    $lastSyncAt = isset($settingsMap['last_lifecycle_sync_at'])
        ? strtotime($settingsMap['last_lifecycle_sync_at'])
        : false;
    $needsThrottleRefresh = $force || !$lastSyncAt || (($nowStamp - $lastSyncAt) >= 60);

    $markedAbsent = 0;
    $preparedNext = 0;

    // Always ensure today's records exist if none exist yet, or periodically for newly added students
    $checkTodayStmt = $db->prepare("SELECT COUNT(*) FROM attendance WHERE attendance_date = ?");
    $checkTodayStmt->execute([$today]);
    $todayCount = (int)$checkTodayStmt->fetchColumn();

    if ($todayCount === 0 || $needsThrottleRefresh) {
        ensureDateAttendanceRows($db, $today);
    }

    // Close out any previous days still left 'pending' -> 'absent'
    if ($needsThrottleRefresh) {
        $pastStmt = $db->prepare(
            "UPDATE attendance
             SET status = 'absent', updated_at = NOW()
             WHERE attendance_date < ? AND status = 'pending'"
        );
        $pastStmt->execute([$today]);
        $markedAbsent += $pastStmt->rowCount();
    }

    // Cut off today's remaining 'pending' -> 'absent' once absent_time is reached
    if ($isAfterAbsent) {
        $lastAbsentDate = $settingsMap['last_absent_sync_date'] ?? '';
        if ($force || $lastAbsentDate !== $today || $needsThrottleRefresh) {
            $absentStmt = $db->prepare(
                "UPDATE attendance
                 SET status = 'absent', updated_at = NOW()
                 WHERE attendance_date = ? AND status = 'pending'"
            );
            $absentStmt->execute([$today]);
            $markedAbsent += $absentStmt->rowCount();
            upsertAttendanceSetting($db, 'last_absent_sync_date', $today);
        }
    }

    // After reset_time (e.g. 15:00), prepare tomorrow's 'pending' records while preserving today's history
    if ($isAfterReset) {
        $lastResetDate = $settingsMap['last_reset_sync_date'] ?? '';
        if ($force || $lastResetDate !== $today || $needsThrottleRefresh) {
            $preparedNext = ensureDateAttendanceRows($db, $tomorrow);
            upsertAttendanceSetting($db, 'last_reset_sync_date', $today);
        }
    }

    if ($needsThrottleRefresh) {
        upsertAttendanceSetting($db, 'last_lifecycle_sync_at', date('Y-m-d H:i:s', $nowStamp));
    }

    return array_merge($schedule, [
        'today'           => $today,
        'tomorrow'        => $tomorrow,
        'now_time'        => $nowTime,
        'is_late_period'  => ($nowTime > $lateTimeSec),
        'is_after_absent' => $isAfterAbsent,
        'is_after_reset'  => $isAfterReset,
        'marked_absent'   => $markedAbsent,
        'prepared_next'   => $preparedNext,
    ]);
}
