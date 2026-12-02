<?php
/**
 * S.P.O.T.-IT — Auth Service DB
 * Database: spotit_auth_db
 * Tables:   users, login_attempts, notifications, password_resets, tour_status
 *
 * MICROSERVICES: This file only connects to spotit_auth_db.
 * Do NOT add other database connections here.
 */
require_once __DIR__ . '/../../config/env.php';

function getAuthDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . AUTH_DB_NAME . ";charset=utf8mb4",
                AUTH_DB_USER,
                AUTH_DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Auth DB connection failed', 'detail' => $e->getMessage()]);
            exit();
        }
    }
    return $pdo;
}

// ── User Management (migration 21) ────────────────────────────────
// Roles: 'staff' is treated as admin everywhere else (CLAUDE.md §2), so the
// "admin" filter and the last-admin rule count both.

/** Users for the management list. $f: q (name / email / ID), role (admin|student), status. */
function am_users(PDO $pdo, array $f, int $limit = 500): array
{
    $w = []; $p = [];
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $w[] = '(full_name LIKE ? OR email LIKE ? OR id_number LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        array_push($p, $like, $like, $like);
    }
    if (($f['role'] ?? '') === 'admin')   $w[] = "role IN ('admin','staff')";
    if (($f['role'] ?? '') === 'student') $w[] = "role = 'student'";
    if (in_array($f['status'] ?? '', ['active', 'archived', 'banned', 'deleted'], true)) { $w[] = 'account_status = ?'; $p[] = $f['status']; }
    $st = $pdo->prepare(
        "SELECT id, full_name, email, id_number, role, auth_provider, account_status, status_reason, status_at,
                email_verified, last_login_at, created_at
           FROM users" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . "
          ORDER BY (account_status = 'active') DESC, (role IN ('admin','staff')) DESC, full_name
          LIMIT " . max(1, min($limit, 2000))
    );
    $st->execute($p);
    return $st->fetchAll();
}

/** Counts for the summary strip: total, admins, students, and per status. */
function am_user_counts(PDO $pdo): array
{
    $r = $pdo->query(
        "SELECT COUNT(*) total,
                SUM(role IN ('admin','staff') AND account_status = 'active') admins,
                SUM(role = 'student' AND account_status = 'active') students,
                SUM(account_status = 'active') active, SUM(account_status = 'archived') archived,
                SUM(account_status = 'banned') banned, SUM(account_status = 'deleted') deleted
           FROM users"
    )->fetch() ?: [];
    return array_map('intval', $r);
}

/** One user row (any status), or null. */
function am_user(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare("SELECT id, full_name, email, role, account_status FROM users WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Active admins (admin + staff). The last one can never be removed or demoted. */
function am_active_admin_count(PDO $pdo): int
{
    return (int)$pdo->query("SELECT COUNT(*) FROM users WHERE account_status = 'active' AND role IN ('admin','staff')")->fetchColumn();
}

/* ── Online now (Social Feed) ─────────────────────────────────────────────── */

/** Seconds since the last check-in during which an account counts as online. */
const AU_ONLINE_WINDOW = 90;

/** Records that this account has a page open now (auth/presence.php). */
function au_touch_seen(PDO $pdo, int $id): void
{
    $pdo->prepare("UPDATE users SET last_seen_at = NOW() WHERE id = ? AND account_status = 'active'")->execute([$id]);
}

/** Active accounts seen within AU_ONLINE_WINDOW, most recent first. Name and role only, never ID numbers. */
function au_online_users(PDO $pdo, int $limit = 60): array
{
    $st = $pdo->prepare("SELECT id, full_name, role, last_seen_at FROM users
                          WHERE account_status = 'active' AND last_seen_at >= NOW() - INTERVAL " . AU_ONLINE_WINDOW . " SECOND
                          ORDER BY last_seen_at DESC LIMIT " . max(1, min(200, $limit)));
    $st->execute();
    return $st->fetchAll();
}
