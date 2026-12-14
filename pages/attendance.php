<?php
/**
 * Attendance Today Page
 */
require_once __DIR__ . '/../includes/auth.php';
requireLogin();

$pageTitle = 'เข้าเรียนวันนี้';
$pageScripts = ['attendance.js'];

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<main class="main-content fade-in">
    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h1 class="page-title">เข้าเรียนวันนี้</h1>
            <p class="page-subtitle">แสดงข้อมูลการเข้าเรียนแบบ Real-time ประจำวันที่ <span id="currentDateTxt"></span></p>
            <p id="scheduleStatusTxt" style="font-size: 0.82rem; color: var(--text-muted); margin-top: 4px; margin-bottom: 0;">กำลังโหลดกติกาเวลา...</p>
        </div>
        <?php if (isAdmin()): ?>
        <button type="button" id="btnOpenScheduleModal" class="btn-secondary-custom">
            <i data-lucide="sliders-horizontal" class="icon"></i> ตั้งค่าเวลาเข้าเรียน
        </button>
        <?php endif; ?>
    </div>

    <div class="panel">
        <div class="panel-header">
            <div class="filter-bar w-100">
                <div class="position-relative">
                    <input type="text" id="searchInput" class="search-input" placeholder="ค้นหารหัส หรือ ชื่อ-สกุล..." autocomplete="off">
                    <i data-lucide="search" class="icon" style="position: absolute; right: 12px; top: 10px; width: 16px; height: 16px; color: var(--text-muted);"></i>
                </div>
                
                <select id="statusFilter" class="filter-select">
                    <option value="">สถานะทั้งหมด</option>
                    <option value="present">เข้าเรียนแล้ว</option>
                    <option value="late">มาสาย</option>
                    <option value="pending">ยังไม่เข้าเรียน</option>
                    <option value="absent">ขาดเรียน</option>
                </select>

                <select id="roomFilter" class="filter-select">
                    <option value="">ทุกห้องเรียน</option>
                    <option value="ปวส.1/11">ปวส.1/11</option>
                    <option value="ปวส.1/12">ปวส.1/12</option>
                </select>

                <div class="ms-auto" id="lastUpdateTxt" style="font-size: 0.75rem; color: var(--text-muted);">
                    อัปเดตล่าสุด: กำลังโหลด...
                </div>
            </div>
        </div>
        <div class="panel-body no-padding" style="overflow-x: auto;">
            <table class="data-table">
                <thead>
                    <tr>
                        <th style="width: 80px;">ห้องเรียน</th>
                        <th style="width: 140px;">รหัสนักศึกษา (11หลัก)</th>
                        <th style="width: 100px;">รหัสกด (6หลัก)</th>
                        <th>ชื่อ - นามสกุล</th>
                        <th style="width: 120px;">เวลาเข้าเรียน</th>
                        <th style="width: 140px;">สถานะ</th>
                    </tr>
                </thead>
                <tbody id="attendanceTableBody">
                    <tr><td colspan="6" class="text-center py-4">กำลังโหลดข้อมูล...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</main>

<?php if (isAdmin()): ?>
<div id="scheduleModal" class="custom-modal-overlay" style="display: none;" onclick="if(event.target === this) this.style.display='none';">
    <div class="custom-modal-content" style="max-width: 440px;">
        <div class="custom-modal-header">
            <h5 class="custom-modal-title">
                <i data-lucide="clock" style="width: 18px; height: 18px; color: var(--accent);"></i>
                ตั้งค่าเวลาเช็คชื่อ (Admin)
            </h5>
            <button type="button" class="btn-close-modal" onclick="document.getElementById('scheduleModal').style.display='none'">&times;</button>
        </div>
        <form id="scheduleSettingsForm">
            <div class="custom-modal-body">
                <div class="form-group mb-3">
                    <label class="form-label" for="inputLateTime">เวลาเริ่มนับว่ามาสาย (หลังเวลานี้ = มาสาย)</label>
                    <input type="time" id="inputLateTime" class="form-control-custom" value="09:00" required>
                </div>
                <div class="form-group mb-3">
                    <label class="form-label" for="inputAbsentTime">เวลาตัดขาดเรียน (ยังไม่กดรหัส = ขาดเรียน)</label>
                    <input type="time" id="inputAbsentTime" class="form-control-custom" value="15:00" required>
                </div>
                <div class="form-group mb-2">
                    <label class="form-label" for="inputResetTime">เวลารีเซ็ตเตรียมข้อมูลวันพรุ่งนี้</label>
                    <input type="time" id="inputResetTime" class="form-control-custom" value="15:00" required>
                </div>
            </div>
            <div class="custom-modal-footer d-flex gap-2">
                <button type="button" class="btn-secondary-custom w-50 justify-content-center" onclick="document.getElementById('scheduleModal').style.display='none'">ยกเลิก</button>
                <button type="submit" class="btn-primary-custom w-50 justify-content-center">บันทึกเวลา</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const options = { year: 'numeric', month: 'long', day: 'numeric' };
        document.getElementById('currentDateTxt').textContent = new Date().toLocaleDateString('th-TH', options);

        const openBtn = document.getElementById('btnOpenScheduleModal');
        const modal = document.getElementById('scheduleModal');
        const form = document.getElementById('scheduleSettingsForm');
        if (openBtn && modal && form) {
            openBtn.addEventListener('click', async () => {
                modal.style.display = 'flex';
                try {
                    const res = await fetch('../api/attendance_settings.php');
                    const json = await res.json();
                    if (json.success && json.schedule) {
                        document.getElementById('inputLateTime').value = json.schedule.late_time;
                        document.getElementById('inputAbsentTime').value = json.schedule.absent_time;
                        document.getElementById('inputResetTime').value = json.schedule.reset_time;
                    }
                } catch (e) { console.error(e); }
            });

            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                try {
                    const res = await fetch('../api/attendance_settings.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            late_time: document.getElementById('inputLateTime').value,
                            absent_time: document.getElementById('inputAbsentTime').value,
                            reset_time: document.getElementById('inputResetTime').value
                        })
                    });
                    const json = await res.json();
                    if (json.success) {
                        modal.style.display = 'none';
                        showToast('success', 'บันทึกสำเร็จ', json.message);
                        document.getElementById('statusFilter').dispatchEvent(new Event('change'));
                    } else {
                        showToast('error', 'บันทึกไม่สำเร็จ', json.message || 'กรุณาตรวจสอบข้อมูล');
                    }
                } catch (err) {
                    showToast('error', 'เกิดข้อผิดพลาด', 'ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ได้');
                }
            });
        }
    });
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
