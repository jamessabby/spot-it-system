<?php
/**
 * S.P.O.T.-IT — Page access guard
 * pages/partials/guard.php
 *
 * Include this immediately after config/env.php on every page that is not
 * deliberately public.
 *
 * WHY IT EXISTS
 * Every page that is not deliberately public must check the session itself.
 * Protecting only the data endpoints in auth/ is not enough: on a public URL the
 * admin interface (room names, monitoring layout, user management, logs) would
 * otherwise be served to anyone who guesses a file name.
 *
 * WHY NOT service_bootstrap.php
 * ms_require_auth() lives there, but that file eagerly opens all four service
 * database connections. Pages that render their own shell and fetch data over
 * AJAX do not need a single one of them. Checking $_SESSION costs nothing;
 * env.php has already started the session.
 *
 * ROLE MODEL (CLAUDE.md §2): 'staff' is normalised to 'admin' at login, so
 * there are only two effective roles - admin and student.
 */

if (!defined('SITE_URL')) {
    // Defensive: a page that forgot to include env.php first would otherwise
    // have no session at all and silently pass every check below.
    require_once __DIR__ . '/../../config/env.php';
}

if (!function_exists('spotit_require_login')) {
    /**
     * Any authenticated user. Use on pages shared by students and admins
     * (profile, settings, forum, notifications, lost-and-found threads).
     */
    function spotit_require_login(): void
    {
        if (empty($_SESSION['user_id'])) {
            header('Location: login.php?error=login_required');
            exit();
        }
    }

    /**
     * Admin only. Use on anything under Monitoring or Management - the room
     * dashboards, camera setup, user management, system logs.
     *
     * A logged-in student who opens an admin URL gets the "Authorized personnel
     * only" page (pages/403.php, HTTP 403) with a way back to their dashboard:
     * they are signed in, just not allowed here, so a login form would confuse.
     */
    function spotit_require_admin(): void
    {
        if (empty($_SESSION['user_id'])) {
            header('Location: login.php?error=login_required');
            exit();
        }
        if (($_SESSION['user_role'] ?? '') !== 'admin') {
            require __DIR__ . '/../403.php';
            exit();
        }
    }
}
