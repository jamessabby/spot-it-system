<?php
/**
 * S.P.O.T.-IT — User Service DB
 * Database: spotit_user_db
 * Tables:   user_profiles, user_settings
 *
 * MICROSERVICES: This file only connects to spotit_user_db.
 */
require_once __DIR__ . '/../../config/env.php';

function getUserDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . USER_DB_NAME . ";charset=utf8mb4",
                USER_DB_USER,
                USER_DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            $pdo->exec("SET time_zone = '+08:00'");
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['error' => 'User DB connection failed']);
            exit();
        }
    }
    return $pdo;
}

/** Profile photo paths (uploads/avatars/...) for a list of user ids: [user_id => path]. */
function up_profile_photos(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $st = $pdo->prepare("SELECT user_id, profile_pic FROM user_profiles WHERE user_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND profile_pic IS NOT NULL");
    $st->execute($ids);
    $out = [];
    foreach ($st as $r) if (preg_match('#^uploads/avatars/[A-Za-z0-9_.-]+$#', (string)$r['profile_pic'])) $out[(int)$r['user_id']] = $r['profile_pic'];
    return $out;
}

/** Of these accounts, the ones that switched off "Show me in Online now" (Settings > Privacy). */
function up_hidden_online(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $st = $pdo->prepare("SELECT user_id, settings_json FROM user_settings WHERE user_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->execute($ids);
    $out = [];
    foreach ($st as $r) {
        $s = json_decode((string)$r['settings_json'], true);
        if (is_array($s) && array_key_exists('privacy_show_status', $s) && !$s['privacy_show_status']) $out[] = (int)$r['user_id'];
    }
    return $out;
}
