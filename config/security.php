<?php
/**
 * S.P.O.T.-IT — Form security helpers (CSRF + CAPTCHA)
 * config/security.php
 *
 * Included automatically by config/env.php, which has already started the
 * session. Both pages/ and auth/ get these with no extra include.
 *
 * WHY THIS EXISTS
 * Login and sign-up check a CSRF token and a CAPTCHA on the server, not only on
 * the form: the token is stored in the session and compared with hash_equals(),
 * and the CAPTCHA answer lives only in the session. The privacy policy and
 * CLAUDE.md §2 both promise this.
 *
 * WHY AN ARITHMETIC CAPTCHA AND NOT reCAPTCHA OR AN IMAGE
 *   - reCAPTCHA needs a Google account, a site key, and a live callout to
 *     Google on every login. That is a third-party dependency and an outbound
 *     network call on the critical auth path, for a system that has to demo
 *     offline on one laptop if campus internet fails (DEPLOYMENT_GUIDE §11).
 *   - An image CAPTCHA needs ext-gd, which is NOT enabled in this PHP build
 *     (verified: extension_loaded('gd') === false).
 *
 * So: a small arithmetic challenge whose answer lives ONLY in the session and
 * is checked server-side. It is honest about what it is, needs nothing
 * external, and stops the naive scripted-POST case this actually faces. It is
 * not proof against a targeted attacker who parses the question — nothing at
 * this tier is, which is why the real brute-force defence remains the
 * login_attempts lockout in service_bootstrap.php.
 */

// ── CSRF ──────────────────────────────────────────────────────────────────────

if (!function_exists('spotit_csrf_token')) {
    /**
     * The session's CSRF token, created once and reused for the session's life.
     *
     * Per-session rather than per-form: a per-form token breaks the moment a
     * user opens two tabs, and this app's forms are all AJAX-submitted from
     * pages that may sit open for a while.
     */
    function spotit_csrf_token(): string
    {
        if (empty($_SESSION['spotit_csrf'])) {
            $_SESSION['spotit_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['spotit_csrf'];
    }

    /**
     * Constant-time check of a submitted token. Returns false when the session
     * has no token at all, so a request that arrives with no session cannot
     * pass by submitting an empty string.
     */
    function spotit_csrf_verify(?string $submitted): bool
    {
        if (empty($_SESSION['spotit_csrf']) || $submitted === null || $submitted === '') {
            return false;
        }
        return hash_equals($_SESSION['spotit_csrf'], $submitted);
    }

    /**
     * Guard for the session-authenticated AJAX endpoints under auth/ — the
     * ones a logged-in browser calls to change data (claims, detection
     * review, room/ROI config, settings, forum posts, ...). They are reached
     * only through fetch() from pages this app renders, which all load
     * spotit.js and therefore send the token as the X-CSRF-Token header
     * (set from the <meta name="spotit-csrf"> tag partials/sidebar.php / partials/guard.php
     * emit) — a cross-site form or script on another origin cannot read
     * that meta tag or set that header, so it cannot pass this check even
     * while riding the victim's session cookie.
     *
     * Deliberately NOT used by the detector ingest endpoints
     * (ingest_detection.php, ingest_baseline.php, ingest_live_frame.php,
     * detector_heartbeat.php, detector_state.php) or by login/signup/reset
     * — those authenticate with SPOTIT_DETECTION_KEY or their own
     * long-lived form-field token respectively, not a browser session, so
     * this header does not apply to them.
     */
    function spotit_require_csrf(): void
    {
        $submitted = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
        if (!spotit_csrf_verify($submitted)) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Invalid or missing security token. Please refresh the page and try again.']);
            exit();
        }
    }
}

// ── CAPTCHA ───────────────────────────────────────────────────────────────────

if (!defined('SPOTIT_CAPTCHA_TTL')) {
    // Five minutes. Long enough to fill in a signup form unhurried, short
    // enough that a scraped question is not reusable later.
    define('SPOTIT_CAPTCHA_TTL', 300);
}

if (!function_exists('spotit_captcha_new')) {
    /**
     * Generate a fresh challenge and store its answer in the session.
     *
     * @return string The human-readable question, e.g. "7 + 4".
     */
    function spotit_captcha_new(): string
    {
        // Small operands and no negative results: this is a bot gate, not a
        // numeracy test, and a confusing question just punishes real users.
        $a = random_int(2, 9);
        $b = random_int(2, 9);

        if (random_int(0, 1) === 1) {
            $question = "{$a} + {$b}";
            $answer   = $a + $b;
        } else {
            // Order the operands so the result is never negative, and never let
            // them be equal: an answer of "0" looks like an unanswered field,
            // both to the user and to the JS that enables the submit button.
            if ($a === $b) {
                $b = ($b > 2) ? $b - 1 : $b + 1;
            }
            $hi = max($a, $b);
            $lo = min($a, $b);
            $question = "{$hi} - {$lo}";
            $answer   = $hi - $lo;
        }

        $_SESSION['spotit_captcha'] = [
            'answer'  => (string) $answer,
            'expires' => time() + SPOTIT_CAPTCHA_TTL,
        ];

        return $question;
    }

    /**
     * Verify a submitted answer.
     *
     * SINGLE USE: the stored challenge is cleared on every call, pass or fail.
     * Without that, one solved CAPTCHA would authorise unlimited POSTs, which
     * is precisely the replay the widget is supposed to prevent — and it would
     * also let an attacker retry a wrong answer until they hit it.
     *
     * @return array{ok: bool, error: string} error is '' when ok.
     */
    function spotit_captcha_verify(?string $submitted): array
    {
        $challenge = $_SESSION['spotit_captcha'] ?? null;
        unset($_SESSION['spotit_captcha']);

        if (!is_array($challenge) || !isset($challenge['answer'], $challenge['expires'])) {
            return ['ok' => false, 'error' => 'Security check expired. A new question has been loaded — please try again.'];
        }

        if (time() > (int) $challenge['expires']) {
            return ['ok' => false, 'error' => 'Security check expired. A new question has been loaded — please try again.'];
        }

        $submitted = trim((string) $submitted);
        if ($submitted === '' || !hash_equals((string) $challenge['answer'], $submitted)) {
            return ['ok' => false, 'error' => 'Security check answer was incorrect. Please try the new question.'];
        }

        return ['ok' => true, 'error' => ''];
    }
}

// ── Cloudflare Turnstile ──────────────────────────────────────────────────────

if (!function_exists('spotit_turnstile_verify')) {
    /**
     * Verify a Cloudflare Turnstile response token.
     *
     * @param string|null $token The 'cf-turnstile-response' submitted by the client form.
     * @param string|null $remoteIp The client's IP address.
     * @return array{ok: bool, error: string}
     */
    function spotit_turnstile_verify(?string $token, ?string $remoteIp = null): array
    {
        $token = trim((string) $token);
        if ($token === '') {
            return ['ok' => false, 'error' => 'Please complete the Cloudflare security verification.'];
        }

        $secret = defined('CF_TURNSTILE_SECRET_KEY') ? CF_TURNSTILE_SECRET_KEY : '';
        $postFields = [
            'secret'   => $secret,
            'response' => $token,
        ];
        if (!empty($remoteIp)) {
            $postFields['remoteip'] = $remoteIp;
        }

        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);

        $response = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            error_log('[Cloudflare Turnstile] cURL error: ' . ($curlErr ?: "HTTP {$httpCode}"));
            return ['ok' => false, 'error' => 'Security verification service unavailable. Please try again.'];
        }

        $result = json_decode($response, true);
        if (!is_array($result) || empty($result['success'])) {
            $errCodes = !empty($result['error-codes']) ? implode(', ', (array) $result['error-codes']) : 'unknown';
            error_log('[Cloudflare Turnstile] Verification failed: ' . $errCodes);
            return ['ok' => false, 'error' => 'Security check failed. Please verify again.'];
        }

        return ['ok' => true, 'error' => ''];
    }
}

// ── Password rules ──────────────────────────────────────────────
// ONE definition used by signup_handler.php and reset_password.php, and
// mirrored by the live checklist in assets/js/password-rules.js. Before this,
// signup checked only length while reset checked four rules, so the same
// account could be created with a password it could never be reset to.
if (!function_exists('spotit_password_problem')) {
    /** Returns null if the password meets every rule, else the first failure. */
    function spotit_password_problem(string $pw): ?string
    {
        if (strlen($pw) < 8)                    return 'Password must be at least 8 characters.';
        if (!preg_match('/[A-Z]/', $pw))         return 'Password must contain an uppercase letter.';
        if (!preg_match('/[a-z]/', $pw))         return 'Password must contain a lowercase letter.';
        if (!preg_match('/\d/', $pw))            return 'Password must contain a number.';
        if (!preg_match('/[^A-Za-z0-9]/', $pw))  return 'Password must contain a special character.';
        return null;
    }
}

// ── University ID ───────────────────────────────────────────────
// DLSU-D student numbers are 9 digits with no dash, e.g. 202330005. Spaces and
// dashes typed out of habit (2023-30005) are stripped, so an older dashed ID
// and the plain one are the same value.
if (!function_exists('spotit_normalize_student_id')) {
    function spotit_normalize_student_id(string $raw): string
    {
        return preg_replace('/[\s\-]/', '', trim($raw));
    }
    /** Null if valid, else a message for the user. */
    function spotit_student_id_problem(string $normalized): ?string
    {
        return preg_match('/^\d{9}$/', $normalized) ? null
            : 'University ID must be exactly 9 digits, e.g. 202330005.';
    }
}
