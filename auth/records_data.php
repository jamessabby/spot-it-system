<?php
/**
 * S.P.O.T.-IT — Records data (Analytics, System Logs, Audit Log)
 * auth/records_data.php   GET, admin only, read-only, JSON
 *
 *   ?view=analytics                      figures from monitoring, Lost & Found and posts
 *   ?view=logs&group=&room=&q=&since=    monitoring_logs rows, newest first (since = only newer)
 *   ?view=audit&user=&since=             only actions taken by people, plus per-person counts
 *
 * The pages poll this every few seconds while they are open, so a new detection,
 * claim or review shows up without reloading. Each service is read through its own
 * connection (services/<service>/db.php); names of people come from the auth service.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

ms_require_auth('../pages/login.php');
if (!in_array($_SESSION['user_role'] ?? '', ['admin', 'staff'], true)) ms_json(['success' => false, 'message' => 'Admin role required.'], 403);

$view = $_GET['view'] ?? 'analytics';

/** Attach plain labels, groups and people's names to log rows. */
function rd_rows(PDO $authPdo, array $rows): array
{
    $names = ms_get_users_by_ids($authPdo, array_column($rows, 'triggered_by'));
    return array_map(function ($r) use ($names) {
        $t = ms_log_type_info($r['event_type']);
        $u = $r['triggered_by'] ? ($names[(int)$r['triggered_by']] ?? null) : null;
        return [
            'id'      => (int)$r['log_id'],
            'at'      => $r['logged_at'],
            'type'    => $r['event_type'],
            'label'   => $t['label'],
            'group'   => $t['group'],
            'room'    => $r['room_id'],
            'message' => (string)$r['event_message'],
            'by'      => $u ? $u['full_name'] : ($r['triggered_by'] ? 'User #' . (int)$r['triggered_by'] : 'System'),
            'by_id'   => $r['triggered_by'] ? (int)$r['triggered_by'] : null,
        ];
    }, $rows);
}

try {
    switch ($view) {
        case 'analytics':
            ms_json([
                'success'   => true,
                'at'        => date('Y-m-d H:i:s'),
                'monitor'   => ms_records_monitor_stats($monitorPdo),
                'lostfound' => lf_records_stats($lfPdo),
                'posts'     => cm_records_stats($communityPdo),
            ]);

        case 'logs':
            $f = [
                'group' => array_key_exists($_GET['group'] ?? '', MS_LOG_GROUPS) ? $_GET['group'] : '',
                'room'  => preg_match('/^[A-Z0-9_]{1,20}$/', $_GET['room'] ?? '') ? $_GET['room'] : '',
                'q'     => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80),
            ];
            $rows = ms_records_logs($monitorPdo, $f, 200, (int)($_GET['since'] ?? 0));
            ms_json(['success' => true, 'at' => date('Y-m-d H:i:s'), 'rows' => rd_rows($authPdo, $rows),
                     'groups' => MS_LOG_GROUPS]);

        case 'audit':
            $f = ['people' => true, 'user' => (int)($_GET['user'] ?? 0),
                  'group' => array_key_exists($_GET['group'] ?? '', MS_LOG_GROUPS) ? $_GET['group'] : '',
                  'q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80)];
            $rows  = ms_records_logs($monitorPdo, $f, 200, (int)($_GET['since'] ?? 0));
            $stats = ms_records_audit_stats($monitorPdo);
            $ids   = array_column($stats['people'], 'id');
            $names = ms_get_users_by_ids($authPdo, $ids);
            $pics  = up_profile_photos($userPdo, $ids);
            ms_json([
                'success' => true,
                'at'      => date('Y-m-d H:i:s'),
                'rows'    => rd_rows($authPdo, $rows),
                'summary' => ['today' => $stats['today'], 'week' => $stats['week'], 'month' => $stats['month'],
                              'groups' => $stats['groups'], 'people' => count($stats['people'])],
                'groups'  => MS_LOG_GROUPS,
                'people'  => array_map(fn($p) => [
                    'id'     => $p['id'],
                    'name'   => $names[$p['id']]['full_name'] ?? ('User #' . $p['id']),
                    'role'   => in_array($names[$p['id']]['role'] ?? '', ['admin', 'staff'], true) ? 'Admin' : 'Student',
                    'photo'  => isset($pics[$p['id']]) ? '../' . $pics[$p['id']] : null,
                    'n'      => $p['n'],
                    'last'   => $p['last'],
                    'groups' => $p['groups'],
                ], $stats['people']),
            ]);

        default:
            ms_json(['success' => false, 'message' => 'Unknown view.'], 400);
    }
} catch (Throwable $e) {
    error_log('[SPOT-IT] records_data: ' . $e->getMessage());
    ms_json(['success' => false, 'message' => 'Could not load the records.'], 500);
}
