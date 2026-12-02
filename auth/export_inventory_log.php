<?php
/**
 * S.P.O.T.-IT — Inventory logbook export (CSV, opens in Excel)
 * auth/export_inventory_log.php
 *
 * GET status[]=open|recovered|dismissed (open = pending + potential + confirmed_missing; the single values still work)
 *     period=today|week|month|date|all  date=YYYY-MM-DD  room=ROOM_ID
 * Admin/staff only (read-only, so no CSRF; same as export_records.php).
 *
 * Layout is a record, not a data dump: a title block (what, when, which
 * filters, who exported it), then one row per detection with plain-language
 * status and readable dates. UTF-8 with BOM so Excel shows ñ and · correctly.
 * Uses the same query as the on-screen logbook (services/monitoring/db.php).
 */
require_once __DIR__ . '/service_bootstrap.php';
ms_require_auth('../pages/login.php');
if (!in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true)) {
    http_response_code(403); exit('Admin role required.');
}

$asked = (array)($_GET['status'] ?? []);
if (in_array('open', $asked, true)) array_push($asked, 'pending', 'potential', 'confirmed_missing');
$statuses = array_values(array_unique(array_intersect($asked, array_keys(MS_INV_STATUS))));
$period   = in_array($_GET['period'] ?? '', ['today', 'week', 'month', 'date', 'all'], true) ? $_GET['period'] : 'today';
$date     = (string)($_GET['date'] ?? '');
$room     = strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($_GET['room'] ?? '')));
$camera    = in_array((int)($_GET['camera'] ?? 0), [1, 2], true) ? (int)$_GET['camera'] : 0;
$equipment = trim((string)($_GET['equipment'] ?? ''));
[$from, $to] = ms_inv_period($period, $date);
$rows = ms_inventory_log($monitorPdo, $statuses, $from, $to, $room, 20000, $camera, $equipment);

$periodLabel = match ($period) {
    'today' => 'Today, ' . date('F j, Y'),
    'week'  => 'This week (' . date('M j', strtotime($from)) . ' – ' . date('M j, Y', strtotime($to)) . ')',
    'month' => 'This month (' . date('F Y') . ')',
    'date'  => date('F j, Y', strtotime($from)),
    default => 'All records',
};
$statusLabel = $statuses ? implode(', ', array_unique(array_map(fn($s) => MS_INV_STATUS[$s], $statuses))) : 'All statuses';

$fname = 'SPOT-IT_Inventory_Log_' . ($period === 'date' ? date('Y-m-d', strtotime($from)) : $period . '_' . date('Y-m-d')) . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $fname . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // BOM for Excel
$put = fn(array $r) => fputcsv($out, $r);

$put(['S.P.O.T.-IT — Inventory Detection Log']);
$put(['De La Salle University – Dasmariñas · CEAT Laboratories']);
$put([]);
$put(['Period', $periodLabel]);
$put(['Status shown', $statusLabel]);
$put(['Room', $room !== '' ? $room : 'All rooms']);
$put(['Camera', [0 => 'All cameras', 1 => 'LEFT · Camera 1', 2 => 'RIGHT · Camera 2'][$camera]]);
if ($equipment !== '') $put(['Equipment', $equipment]);
$put(['Records', count($rows)]);
$put(['Exported by', ($_SESSION['user_name'] ?? 'Admin') . ' on ' . date('F j, Y g:i A')]);
$put([]);
$put(['No.', 'Event ID', 'Date', 'Time', 'Room', 'Room name', 'Camera', 'Item / zone', 'Status', 'Last updated', 'Snapshot on file', 'Notes']);

$n = 0;
foreach ($rows as $r) {
    $put([
        ++$n,
        $r['detection_id'],
        date('M j, Y', strtotime($r['detected_at'])),
        date('g:i A', strtotime($r['detected_at'])),
        $r['room_id'],
        $r['room_name'] ?? '',
        ms_camera_label($r) ?: '—',
        $r['object_zone'] ?: ($r['object_type'] ?: '—'),
        MS_INV_STATUS[$r['status']] ?? $r['status'],
        $r['updated_at'] ? date('M j, Y g:i A', strtotime($r['updated_at'])) : '',
        ($r['snapshot_path'] ? 'Yes' : 'No') . ($r['snapshot_path_b'] ? ' (+ follow-up)' : ''),
        preg_replace('/\s+/', ' ', (string)$r['notes']),
    ]);
}
if (!$rows) $put(['', 'No records match these filters.']);
$put([]);
$put(['End of log']);
fclose($out);
