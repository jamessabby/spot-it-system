<?php
/**
 * Regression check: every inline <script> in a page must be closed before the
 * next <script> opens.
 *
 *   C:\xampp\php\php.exe tests/check_inline_scripts.php
 *
 * Why: pages/dashboard-admin.php lost a </script> (since at least commit
 * 2ab5707). The browser then parsed the following HTML comment as JavaScript,
 * threw a SyntaxError and discarded the whole block — every dashboard function
 * (event log tabs, event pop-up, staff actions) was silently undefined. PHP lint
 * cannot see this, so this checks the page source structurally. It reads files
 * only; no database or session is used.
 *
 * Second check (2026-11-23), needs Node.js on PATH (skipped with a note if not):
 * every inline script must be valid JavaScript. camera-setup.php had
 * 'Auto-scan needs this room's detector…' — the apostrophe ended the string,
 * the browser threw a SyntaxError and dropped the whole block, so the live
 * calibration feed, Capture Baseline, Setup ROI Zones and the room picker
 * were all dead. PHP echo tags are replaced by 0 and other PHP blocks removed
 * before `node --check`, so this sees what the browser would see.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$pages = glob(__DIR__ . '/../pages/*.php');
$problems = 0;
foreach ($pages as $file) {
    $src = file_get_contents($file);
    // Drop PHP blocks so a "<script" inside PHP strings cannot confuse the scan.
    $html = preg_replace('/<\?php.*?(\?>|$)/s', '', $src);
    $depth = 0;
    $line = 1;
    $issues = [];
    if (preg_match_all('#<(/?)script\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $i => [$tag, $offset]) {
            $isClose = $m[1][$i][0] === '/';
            $line = substr_count($html, "\n", 0, $offset) + 1;
            $selfContained = !$isClose && preg_match('#\bsrc\s*=#i', $tag);
            if ($isClose) {
                $depth--;
                if ($depth < 0) { $issues[] = "stray </script> near line {$line}"; $depth = 0; }
            } else {
                if ($depth > 0) { $issues[] = "<script> opened near line {$line} while a previous one is still open"; }
                $depth++;
            }
        }
    }
    if ($depth > 0) $issues[] = 'a <script> is never closed';
    $name = basename($file);
    if ($issues) {
        $problems++;
        echo "  FAIL  {$name}: " . implode('; ', $issues) . " (line numbers are approximate: PHP blocks removed)\n";
    }
}
echo count($pages) . " pages checked, {$problems} with unclosed or nested <script> tags\n";

// ── JavaScript syntax of each inline script ──────────────────────────────────
$jsBad = 0;
exec('node --version 2>&1', $nv, $rc);
if ($rc !== 0) {
    echo "  NOTE  Node.js not found: JavaScript syntax check skipped\n";
} else {
    $tmp = sys_get_temp_dir() . '/spotit_jscheck_' . getmypid() . '.js';   // node needs a .js name
    $checked = 0;
    foreach (array_merge($pages, glob(__DIR__ . '/../pages/partials/*.php')) as $file) {
        $src = preg_replace('/<\?=.*?\?>/s', '0', file_get_contents($file));
        $src = preg_replace('/<\?php.*?(\?>|$)/s', '', $src);
        preg_match_all('#<script(?![^>]*\bsrc=)[^>]*>(.*?)</script>#is', $src, $m);
        foreach ($m[1] as $i => $js) {
            if (trim($js) === '') continue;
            $checked++;
            file_put_contents($tmp, $js);
            $out = [];
            exec('node --check ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
            if ($rc !== 0) {
                $jsBad++;
                $err = implode(' ', array_filter($out, fn($l) => str_contains($l, 'Error')));
                echo '  FAIL  ' . basename($file) . " inline script #{$i}: {$err}\n";
            }
        }
    }
    @unlink($tmp);
    echo "{$checked} inline scripts syntax-checked, {$jsBad} invalid\n";
}
exit(($problems || $jsBad) ? 1 : 0);
