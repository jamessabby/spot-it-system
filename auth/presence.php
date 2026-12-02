<?php
/**
 * S.P.O.T.-IT — Online now
 * auth/presence.php
 *
 *   POST          this account has a page open: sets users.last_seen_at
 *                 (assets/js/spotit.js calls it every 30 s while a tab is visible)
 *   GET ?list=1   who is online now (seen in the last 90 s), for the Social Feed
 *
 * The list carries name, role and profile photo only, never university ID
 * numbers. Accounts that switched off "Show me in Online now" (Settings >
 * Privacy) are left out; the viewer always sees themself.
 *
 * MICROSERVICES: users (spotit_auth_db) through services/auth/db.php;
 * privacy setting and photos (spotit_user_db) through services/user/db.php.
 */
require_once __DIR__ . '/service_bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['user_id'])) ms_json(['success' => false, 'message' => 'Sign in again.'], 401);
$me = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    spotit_require_csrf();
    session_write_close();
    try { au_touch_seen($authPdo, $me); } catch (Throwable $e) { error_log('[presence] ' . $e->getMessage()); }
    ms_json(['success' => true]);
}

session_write_close();   // polls must not queue behind other requests of this session
try {
    au_touch_seen($authPdo, $me);
    $rows   = au_online_users($authPdo);
    $ids    = array_map(fn($r) => (int)$r['id'], $rows);
    $hidden = array_flip(up_hidden_online($userPdo, $ids));
    $photos = up_profile_photos($userPdo, $ids);
    $people = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        if ($id !== $me && isset($hidden[$id])) continue;
        $people[] = [
            'id'    => $id,
            'name'  => $r['full_name'],
            'role'  => in_array($r['role'], ['admin', 'staff'], true) ? 'Staff' : 'Student',
            'photo' => isset($photos[$id]) ? '../' . $photos[$id] : null,
            'me'    => $id === $me,
        ];
    }
    // Yourself first, then the most recently seen.
    usort($people, fn($a, $b) => $b['me'] <=> $a['me']);
    ms_json(['success' => true, 'people' => $people, 'hidden_self' => isset($hidden[$me])]);
} catch (Throwable $e) {
    error_log('[presence] ' . $e->getMessage());
    ms_json(['success' => false, 'message' => 'Could not load who is online.'], 500);
}
