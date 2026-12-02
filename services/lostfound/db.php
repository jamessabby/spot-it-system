<?php
/**
 * S.P.O.T.-IT — Lost & Found Service DB
 * Database: spotit_lf_db
 * Tables:   recovered_items, surrender_logs, claims
 *
 * MICROSERVICES: This file only connects to spotit_lf_db.
 */
require_once __DIR__ . '/../../config/env.php';

function getLostFoundDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . LF_DB_NAME . ";charset=utf8mb4",
                LF_DB_USER,
                LF_DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Lost & Found DB connection failed']);
            exit();
        }
    }
    return $pdo;
}

// ── Claiming Station tabs ───────────────────────────────────────
// Every tab is a view over the REAL claims.status values — no new status and
// no copy of any row. The mapping:
//
//   pending   → claims.status = 'pending'    (student submitted, nobody reviewed)
//   approved  → claims.status = 'verified'   (staff approved; item NOT yet handed
//                                             over — approval is never "claimed")
//   rejected  → claims.status = 'rejected' within the last LF_REJECTED_ARCHIVE_DAYS
//   archive   → 'claimed' (handed over), 'archived' (older retention runs), and
//               'rejected' older than LF_REJECTED_ARCHIVE_DAYS
//
// "Archive" is therefore automatic and deletes nothing: a row moves tab only
// because its status or age changed.
const LF_REJECTED_ARCHIVE_DAYS = 7;

function lf_claim_tab_where(string $tab): string {
    $d = (int)LF_REJECTED_ARCHIVE_DAYS;
    // Rejection time is not stored separately; verification_notes carries it,
    // so the last update to the row is approximated by submitted_at. Rows are
    // rejected soon after submission in practice, and the cost of the
    // approximation is only which tab a rejected row is listed under.
    return match ($tab) {
        'pending'  => "c.status = 'pending'",
        'approved' => "c.status = 'verified'",
        'rejected' => "c.status = 'rejected' AND c.submitted_at >= NOW() - INTERVAL {$d} DAY",
        'archive'  => "(c.status IN ('claimed','archived')
                        OR (c.status = 'rejected' AND c.submitted_at < NOW() - INTERVAL {$d} DAY))",
        default    => '0',
    };
}

/** Rows for one Claiming Station tab. */
function lf_claims_for_tab(PDO $pdo, string $tab, int $limit = 100): array {
    $where = lf_claim_tab_where($tab);
    $order = in_array($tab, ['pending', 'approved'], true)
        ? 'c.submitted_at ASC'                                   // oldest first: a queue
        : 'COALESCE(c.claimed_at, c.archived_at, c.submitted_at) DESC';
    $stmt = $pdo->prepare(
        "SELECT c.id AS claim_id, c.status, c.claimant_name, c.university_id, c.contact,
                c.item_description AS claim_desc, c.submitted_at, c.claimed_at, c.archived_at,
                c.verification_notes,
                r.item_type, r.item_description AS item_desc, r.room_id, r.snapshot_path
           FROM claims c
           LEFT JOIN recovered_items r ON r.recovery_id = c.recovery_id
          WHERE {$where}
          ORDER BY {$order}
          LIMIT " . max(1, min($limit, 500))
    );
    $stmt->execute();
    return $stmt->fetchAll();
}

/** ['pending'=>n, 'approved'=>n, 'rejected'=>n, 'archive'=>n] */
function lf_claim_tab_counts(PDO $pdo): array {
    $out = [];
    foreach (['pending', 'approved', 'rejected', 'archive'] as $t) {
        $out[$t] = (int)$pdo->query("SELECT COUNT(*) FROM claims c WHERE " . lf_claim_tab_where($t))->fetchColumn();
    }
    return $out;
}

/** Items staff can hand over (recovered, no claim yet). Moved out of claiming-station.php. */
function lf_claimable_items(PDO $pdo): array {
    return $pdo->query(
        "SELECT recovery_id AS id, item_type AS name, room_id AS room, recovered_at AS found,
                item_description AS `desc`, item_tier AS tier
           FROM recovered_items WHERE status = 'recovered' ORDER BY recovered_at DESC"
    )->fetchAll();
}

/** Handoffs completed today. Moved out of claiming-station.php. */
function lf_claims_completed_today(PDO $pdo): array {
    return $pdo->query(
        "SELECT r.item_type AS item, c.claimant_name AS name, c.claimed_at AS `time`
           FROM claims c INNER JOIN recovered_items r ON c.recovery_id = r.recovery_id
          WHERE c.status = 'claimed' AND DATE(c.claimed_at) = CURDATE()
          ORDER BY c.claimed_at DESC"
    )->fetchAll();
}

/** Every recovered item for the Lost & Found board. Moved out of lost-thread.php. */
function lf_recovered_board(PDO $pdo): array {
    return $pdo->query(
        "SELECT recovery_id, room_id, item_description, item_type, item_tier,
                found_location, snapshot_path, recovered_at, source, status, notes
           FROM recovered_items
          WHERE status IN ('recovered','pending_claim')   -- claimed = back with its owner, not here
          ORDER BY recovered_at DESC"
    )->fetchAll();
}

/** One student's claims on Dispensing Room items, newest first (My Claims). */
function lf_user_claims(PDO $pdo, int $userId): array {
    $st = $pdo->prepare(
        "SELECT c.id AS claim_id, c.status, c.submitted_at, c.claimed_at, c.item_description AS claimant_desc,
                r.item_type, r.item_description AS recovered_desc, r.room_id
           FROM claims c
           LEFT JOIN recovered_items r ON r.recovery_id = c.recovery_id
          WHERE c.user_id = ?
          ORDER BY FIELD(c.status, 'verified', 'pending', 'claimed', 'rejected', 'archived'), c.submitted_at DESC"
    );
    $st->execute([$userId]);
    return $st->fetchAll();
}

/** Lost & Found figures for Analytics. */
function lf_records_stats(PDO $pdo): array
{
    $c = $pdo->query(
        "SELECT SUM(status = 'pending') pending, SUM(status = 'verified') approved,
                SUM(status = 'claimed') claimed, SUM(status = 'rejected') rejected,
                SUM(status = 'claimed' AND claimed_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) claimed_month
           FROM claims"
    )->fetch() ?: [];
    return [
        'waiting'        => (int)$pdo->query("SELECT COUNT(*) FROM recovered_items WHERE status IN ('recovered','pending_claim')")->fetchColumn(),
        'hand_ins_month' => (int)$pdo->query("SELECT COUNT(*) FROM surrender_logs WHERE surrendered_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetchColumn(),
        'claims'         => ['pending' => (int)($c['pending'] ?? 0), 'approved' => (int)($c['approved'] ?? 0),
                             'claimed' => (int)($c['claimed'] ?? 0), 'rejected' => (int)($c['rejected'] ?? 0)],
        'claimed_month'  => (int)($c['claimed_month'] ?? 0),
    ];
}
