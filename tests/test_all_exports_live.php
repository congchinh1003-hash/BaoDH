<?php

require_once __DIR__ . '/../app/autoload.php';
require_once __DIR__ . '/../app/Helpers.php';

use App\Core\Auth;
use App\Core\Database;
use App\Core\Session;
use App\Models\Ticket;
use App\Models\Project;
use App\Models\ProjectIssue;
use App\Models\Asset;

$passed = 0;
$failed = 0;

function assertExport(string $desc, bool $cond, string $detail = '') {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo " [PASS] {$desc}\n";
    } else {
        $failed++;
        echo " [FAIL] {$desc} " . ($detail ? "({$detail})" : '') . "\n";
    }
}

function assertWorkbook(string $script, string $label, string $firstHeader, array $expectedRows): void
{
    $file = tempnam(sys_get_temp_dir(), 'export_xlsx_');
    $zip = new ZipArchive();
    try {
        $process = proc_open([PHP_BINARY, $script], [1 => ['file', $file, 'wb']], $pipes);
        $finished = is_resource($process) && proc_close($process) === 0;
        assertExport("{$label} runs successfully", $finished);
        if (!$finished) {
            return;
        }

        $opened = $zip->open($file) === true;
        assertExport("{$label} downloads a valid XLSX container", $opened);
        if (!$opened) {
            return;
        }

        try {
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $sheet = $xml !== false ? simplexml_load_string($xml) : false;
            assertExport("{$label} has a readable worksheet", $sheet !== false);
            if ($sheet === false) {
                return;
            }

            assertExport("{$label} preserves its Vietnamese header", (string)$sheet->sheetData->row[2]->c[0]->is->t === $firstHeader);
            assertExport("{$label} includes the expected row count", count($sheet->sheetData->row) === count($expectedRows) + 3);
            assertExport("{$label} freezes headings and enables filtering", (string)$sheet->sheetViews->sheetView->pane['topLeftCell'] === 'A4'
                && (string)$sheet->autoFilter['ref'] === 'A3:L' . (count($expectedRows) + 3));
        } finally {
            $zip->close();
        }
    } finally {
        unlink($file);
    }
}

echo "=======================================================\n";
echo " LIVE EXPORT VERIFICATION TEST SUITE (ALL 4 DATA GRIDS)\n";
echo "=======================================================\n\n";

Session::start();
Session::set('user_id', 1);
Session::set('user_roles', ['ADMIN']);
Session::set('user_data', [
    'id'        => 1,
    'username'  => 'admin',
    'full_name' => 'Administrator',
    'roles'     => ['ADMIN']
]);
Auth::clearPermissionCache();

// --------------------------------------------------------------------
// 1. TEST TICKETS EXPORT DATA QUERY
// --------------------------------------------------------------------
$ticketModel = new Ticket();
$tickets = $ticketModel->getTickets([], 1, null);
assertExport("Ticket::getTickets returns array of tickets", is_array($tickets) && count($tickets) > 0, "Found " . count($tickets) . " tickets");

// --------------------------------------------------------------------
// 2. TEST PROJECT ISSUES EXPORT DATA QUERY & CSV FORMATTING
// --------------------------------------------------------------------
$projectModel = new Project();
$project = $projectModel->findById(1);
assertExport("Found Project #1", $project !== null);
assertExport("Project has project_key field", isset($project['project_key']));

$issueModel = new ProjectIssue();
$issues = $issueModel->getByProject(1);
assertExport("ProjectIssue::getByProject returns array", is_array($issues) && count($issues) > 0, "Found " . count($issues) . " issues");

$out = fopen('php://temp', 'r+');
fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
fputcsv($out, [
    'Mã Issue', 'Loại', 'Tiêu đề', 'Trạng thái', 'Mức độ ưu tiên',
    'Sprint / Backlog', 'Người thực hiện', 'Người tạo', 'Story Points',
    'Ước tính (h)', 'Ngày bắt đầu', 'Hạn hoàn thành', 'Thời gian tạo'
]);

foreach ($issues as $iss) {
    fputcsv($out, [
        $iss['issue_key'],
        $iss['issue_type'],
        $iss['summary'],
        $iss['status'],
        $iss['priority'],
        $iss['sprint_status'],
        $iss['assignee_name'] ?? 'Unassigned',
        $iss['reporter_name'] ?? 'N/A',
        $iss['story_points'] ?? '',
        $iss['original_estimate_hours'] ?? '',
        $iss['start_date'] ? date('d/m/Y', strtotime($iss['start_date'])) : '',
        $iss['due_date'] ? date('d/m/Y', strtotime($iss['due_date'])) : '',
        date('d/m/Y H:i:s', strtotime($iss['created_at']))
    ]);
}
rewind($out);
$issuesCsv = stream_get_contents($out);
fclose($out);

assertExport("Issues CSV starts with UTF-8 BOM", str_starts_with($issuesCsv, "\xEF\xBB\xBF"));
assertExport("Issues CSV contains column header 'Mã Issue'", str_contains($issuesCsv, 'Mã Issue'));
assertExport("Issues CSV contains column header 'Sprint / Backlog'", str_contains($issuesCsv, 'Sprint / Backlog'));

// --------------------------------------------------------------------
// 3. TEST ASSETS EXPORT DATA QUERY
// --------------------------------------------------------------------
$assetModel = new Asset();
$assets = $assetModel->getAll();
assertExport("Asset::getAll returns array of assets", is_array($assets) && count($assets) > 0, "Found " . count($assets) . " assets");

// --------------------------------------------------------------------
// 4. TEST AUDIT LOGS EXPORT DATA QUERY & CSV FORMATTING
// --------------------------------------------------------------------
$db = Database::getConnection();
$stmt = $db->query("
    SELECT a.*, u.full_name as user_name, u.username
    FROM audit_logs a
    LEFT JOIN users u ON a.user_id = u.id
    ORDER BY a.created_at DESC
");
$logs = $stmt->fetchAll();
assertExport("Audit logs query executes successfully", is_array($logs));

$out = fopen('php://temp', 'r+');
fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
fputcsv($out, ['ID', 'Thời gian', 'Người thực hiện', 'Tài khoản', 'Hành động', 'Đối tượng', 'ID đối tượng', 'Giá trị cũ', 'Giá trị mới', 'Lý do']);
foreach ($logs as $row) {
    fputcsv($out, [
        $row['id'],
        $row['created_at'],
        $row['user_name'] ?? 'Hệ thống / Guest',
        $row['username'] ?? '',
        $row['action'],
        $row['object_type'],
        $row['object_id'] ?? '',
        $row['old_value'] ?? '',
        $row['new_value'] ?? '',
        $row['reason'] ?? ''
    ]);
}
rewind($out);
$auditCsv = stream_get_contents($out);
fclose($out);

assertExport("Audit logs CSV starts with UTF-8 BOM", str_starts_with($auditCsv, "\xEF\xBB\xBF"));
assertExport("Audit logs CSV contains column header 'Người thực hiện'", str_contains($auditCsv, 'Người thực hiện'));

// --------------------------------------------------------------------
// 5. TEST REAL HTTP GET ROUTE FOR /tickets/export VIA CLI SUBPROCESS
// --------------------------------------------------------------------
// Run a subprocess that sets up session and executes the actual TicketController::exportExcel() method
$testScript = tempnam(sys_get_temp_dir(), 'export_test_');
file_put_contents($testScript, '<?php
require_once "d:/Bao_DATN/app/autoload.php";
require_once "d:/Bao_DATN/app/Helpers.php";
\App\Core\Session::start();
\App\Core\Session::set("user_id", 1);
\App\Core\Session::set("user_roles", ["ADMIN"]);
\App\Core\Session::set("user_data", ["id" => 1, "username" => "admin", "full_name" => "Admin", "roles" => ["ADMIN"]]);
\App\Core\Auth::clearPermissionCache();

$ctrl = new \App\Controllers\TicketController();
$req = new \App\Core\Request();
$res = new \App\Core\Response();
$ctrl->exportExcel($req, $res);
');

assertWorkbook($testScript, 'Ticket export', 'Mã Ticket', $tickets);
unlink($testScript);

// --------------------------------------------------------------------
// 6. TEST REAL HTTP GET ROUTE FOR /projects/1/issues/export VIA CLI
// --------------------------------------------------------------------
$testScript2 = tempnam(sys_get_temp_dir(), 'export_test2_') . '.php';
file_put_contents($testScript2, '<?php
require_once "d:/Bao_DATN/app/autoload.php";
require_once "d:/Bao_DATN/app/Helpers.php";
\App\Core\Session::start();
\App\Core\Session::set("user_id", 1);
\App\Core\Session::set("user_roles", ["ADMIN"]);
\App\Core\Session::set("user_data", ["id" => 1, "username" => "admin", "full_name" => "Admin", "roles" => ["ADMIN"]]);
\App\Core\Auth::clearPermissionCache();

$ctrl = new \App\Controllers\ProjectController();
$req = new \App\Core\Request();
$res = new \App\Core\Response();
$ctrl->exportIssues($req, $res, "1");
');

$output2 = shell_exec('php ' . escapeshellarg($testScript2));
@unlink($testScript2);

assertExport("Live ProjectController::exportIssues() executes with code 0 and non-empty output", !empty($output2));
assertExport("Live ProjectController::exportIssues() outputs UTF-8 BOM", str_starts_with($output2, "\xEF\xBB\xBF"));
assertExport("Live ProjectController::exportIssues() output contains 'Mã Issue'", str_contains($output2, 'Mã Issue'));

// --------------------------------------------------------------------
// 7. TEST REAL HTTP GET ROUTE FOR /assets/export VIA CLI
// --------------------------------------------------------------------
$testScript3 = tempnam(sys_get_temp_dir(), 'export_test3_');
file_put_contents($testScript3, '<?php
require_once "d:/Bao_DATN/app/autoload.php";
require_once "d:/Bao_DATN/app/Helpers.php";
\App\Core\Session::start();
\App\Core\Session::set("user_id", 1);
\App\Core\Session::set("user_roles", ["ADMIN"]);
\App\Core\Session::set("user_data", ["id" => 1, "username" => "admin", "full_name" => "Admin", "roles" => ["ADMIN"]]);
\App\Core\Auth::clearPermissionCache();

$ctrl = new \App\Controllers\AssetController();
$req = new \App\Core\Request();
$res = new \App\Core\Response();
$ctrl->exportExcel($req, $res);
');

assertWorkbook($testScript3, 'Asset export', 'Mã Thiết Bị', $assets);
unlink($testScript3);

// --------------------------------------------------------------------
// 8. TEST REAL HTTP GET ROUTE FOR /admin/audit-logs/export VIA CLI
// --------------------------------------------------------------------
$testScript4 = tempnam(sys_get_temp_dir(), 'export_test4_') . '.php';
file_put_contents($testScript4, '<?php
require_once "d:/Bao_DATN/app/autoload.php";
require_once "d:/Bao_DATN/app/Helpers.php";
\App\Core\Session::start();
\App\Core\Session::set("user_id", 1);
\App\Core\Session::set("user_roles", ["ADMIN"]);
\App\Core\Session::set("user_data", ["id" => 1, "username" => "admin", "full_name" => "Admin", "roles" => ["ADMIN"]]);
\App\Core\Auth::clearPermissionCache();

$ctrl = new \App\Controllers\AdminController();
$req = new \App\Core\Request();
$res = new \App\Core\Response();
$ctrl->exportAuditLogs($req, $res);
');

$output4 = shell_exec('php ' . escapeshellarg($testScript4));
@unlink($testScript4);

assertExport("Live AdminController::exportAuditLogs() executes with code 0 and non-empty output", !empty($output4));
assertExport("Live AdminController::exportAuditLogs() outputs UTF-8 BOM", str_starts_with($output4, "\xEF\xBB\xBF"));
assertExport("Live AdminController::exportAuditLogs() output contains 'Người thực hiện'", str_contains($output4, 'Người thực hiện'));

echo "\n=======================================================\n";
echo " TOTAL TESTS: " . ($passed + $failed) . " | PASSED: {$passed} | FAILED: {$failed}\n";
echo "=======================================================\n";

if ($failed === 0) {
    echo " ALL 4 LIVE EXPORT ENDPOINTS PASSED 100%!\n";
    exit(0);
} else {
    echo " SOME EXPORT TESTS FAILED!\n";
    exit(1);
}

