<?php
/**
 * S.P.O.T.-IT — start / stop a room's detector from the website
 * Used by auth/detector_process.php (the switch) and pages/partials/room-list.php.
 *
 * WHY: until now the detector only ran when someone typed scripts\start_detector.bat
 * or installed the Windows service. Room Cameras now has a "Detector" switch.
 *
 * LOCAL MODE ONLY. In remote (hosted) mode the website and the camera are on
 * different machines — the server cannot start a program on the lab PC (§1a of
 * CLAUDE.md), so there the switch is not offered.
 *
 * What it does NOT change: main.py itself. The switch runs exactly what the .bat
 * runs (`py -3 detector\main.py <ROOM>`, plus SPOTIT_CAMERA=2 for camera 2), hidden,
 * with its output in logs/detector_<KEY>.log.
 *
 * Safety rules:
 *  - It only ever STOPS a process it started itself: the id is kept in
 *    runtime/detector_proc_<KEY>.json and is checked to still be a Python
 *    process before taskkill. A detector started from a terminal or the
 *    Windows service is reported as "running outside the website" and left alone.
 *  - It refuses to START a detector whose heartbeat is already live (would mean
 *    two copies on one camera; the Tapo allows only a couple of RTSP clients).
 *
 * "Online" everywhere below = the detector's own heartbeat is fresh
 * (detector_health()), not "we started a process": a process that crashed on
 * start-up is not online.
 */
require_once __DIR__ . '/detector_state.php';

// cmd.exe: the launcher runs main.py under `cmd /c` for its log redirection.
const DETECTOR_PROC_IMAGES = ['cmd.exe', 'py.exe', 'python.exe', 'pythonw.exe', 'python3.exe'];

function detector_proc_file(string $key): string
{
    return __DIR__ . '/../runtime/detector_proc_' . detector_clean_room($key) . '.json';
}

function detector_log_file(string $key): string
{
    return __DIR__ . '/../logs/detector_' . detector_clean_room($key) . '.log';
}

/** 'Detector' for one-camera rooms, 'LEFT camera detector' / 'RIGHT camera detector' otherwise. */
function detector_label(int $camera, bool $twoCams): string
{
    return $twoCams ? detector_camera_side($camera) . ' camera detector' : 'Detector';
}

/** Is the switch available here? Windows + local mode. */
function detector_can_launch(): bool
{
    return SPOTIT_DEPLOY === 'local' && DIRECTORY_SEPARATOR === '\\';
}

/** Image name of a running process id, or null when it is gone. */
function detector_pid_image(int $pid): ?string
{
    if ($pid <= 0) return null;
    $out = @shell_exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH 2>NUL');
    if (!$out || !preg_match('/^"([^"]+)","' . $pid . '"/m', $out, $m)) return null;
    return strtolower($m[1]);
}

/** The process this website started for $key, if it is still running. */
function detector_own_process(string $key): ?array
{
    $f = detector_proc_file($key);
    if (!is_file($f)) return null;
    $p = json_decode((string)@file_get_contents($f), true) ?: [];
    $img = detector_pid_image((int)($p['pid'] ?? 0));
    if ($img === null || !in_array($img, DETECTOR_PROC_IMAGES, true)) {
        @unlink($f);                 // finished or crashed: forget it
        return null;
    }
    return $p;
}

/** Last useful line of a detector log (why it stopped), never the API key. */
function detector_log_tail(string $key): string
{
    $lines = [];
    foreach ([detector_log_file($key), preg_replace('/\.log$/', '.err.log', detector_log_file($key))] as $f) {
        if (is_file($f)) $lines = array_merge($lines, preg_split('/\r?\n/', trim((string)@file_get_contents($f, false, null, max(0, filesize($f) - 4000)))));
    }
    $lines = array_values(array_filter($lines, fn($l) => trim($l) !== ''));
    $last = $lines ? trim(end($lines)) : '';
    if (defined('SPOTIT_DETECTION_KEY') && SPOTIT_DETECTION_KEY !== '') $last = str_replace(SPOTIT_DETECTION_KEY, '***', $last);
    return mb_substr($last, 0, 240);
}

/** Status of one camera's detector. */
function detector_camera_status(string $roomId, int $camera): array
{
    $key  = detector_key($roomId, $camera);
    $h    = detector_health($key);
    $own  = detector_can_launch() ? detector_own_process($key) : null;
    $state = $h['online'] ? 'online' : ($own ? 'starting' : 'offline');
    return [
        'camera'   => $camera,
        'side'     => detector_camera_side($camera),
        'key'      => $key,
        'state'    => $state,
        'online'   => (bool)$h['online'],
        'feed'     => $h['feed_state'] ?? null,
        'fps'      => $h['fps'] ?? null,
        'started_here' => $own !== null,
        'outside'  => $h['online'] && $own === null,   // terminal / Windows service
    ];
}

/**
 * One camera's operational condition for the Alerts page. Pure (no I/O).
 * Each camera is judged on its own heartbeat, so one working camera never
 * makes the other look online.
 *
 * @param array       $cam  detector_camera_status() result
 * @param string|null $ip   the camera's configured address (rooms.camera_ip / camera2_ip)
 * @return array{key:string,label:string,tone:string,problem:bool}
 *   tone: ok | warn | alert | muted;  problem = needs an administrator
 */
function detector_camera_condition(array $cam, ?string $ip): array
{
    $c = fn($key, $label, $tone, $problem) => ['key' => $key, 'label' => $label, 'tone' => $tone, 'problem' => $problem];
    if (trim((string)$ip) === '')      return $c('no_address', 'No camera address set', 'muted', true);
    if (!$cam['online']) {
        return $cam['state'] === 'starting'
            ? $c('starting', 'Detector starting', 'warn', false)
            : $c('detector_off', 'Detector off', 'muted', true);
    }
    return match ($cam['feed'] ?? 'LIVE') {
        'CAMERA_OFFLINE' => $c('camera_offline', 'Camera offline', 'alert', true),
        'RECONNECTING'   => $c('reconnecting', 'Reconnecting', 'warn', true),
        'NO_CAMERA'      => $c('no_camera', 'No camera assigned', 'muted', true),
        default          => $c('online', 'Online', 'ok', false),   // LIVE / STALE
    };
}

/** Status of every camera of a room ($cameraCount 1 or 2). */
function detector_room_status(string $roomId, int $cameraCount): array
{
    $cams = [detector_camera_status($roomId, 1)];
    if ($cameraCount === 2) $cams[] = detector_camera_status($roomId, 2);
    $online = count(array_filter($cams, fn($c) => $c['online']));
    return [
        'room_id'    => $roomId,
        'cameras'    => $cams,
        'online'     => $online > 0,
        'all_online' => $online === count($cams),
        'running'    => $online > 0 || (bool)array_filter($cams, fn($c) => $c['state'] === 'starting'),
        'can_launch' => detector_can_launch(),
    ];
}

/**
 * Start one camera's detector. Returns ['ok'=>bool, 'message'=>string].
 * $apiUrl is the ingest URL main.py should post to (this same site).
 */
function detector_start(string $roomId, int $camera, string $apiUrl, bool $twoCams = false): array
{
    $key = detector_key($roomId, $camera);
    if (!detector_can_launch()) return ['ok' => false, 'message' => 'The detector can only be started from the website on the lab PC (local mode).'];
    if (detector_health($key)['online']) return ['ok' => true, 'message' => detector_label($camera, $twoCams) . ' is already running.'];
    if (detector_own_process($key))      return ['ok' => true, 'message' => detector_label($camera, $twoCams) . ' is already starting.'];

    $root = realpath(__DIR__ . '/..');
    @mkdir($root . '\\logs', 0775, true);
    $python = defined('SPOTIT_PYTHON') ? SPOTIT_PYTHON : 'py';
    $pidFile = $root . '\runtime\launch_' . detector_clean_room($key) . '.pid';

    $env = getenv();
    $env['SPOTIT_DEPLOY']    = 'local';
    $env['API_URL']          = $apiUrl;
    $env['API_KEY']          = SPOTIT_DETECTION_KEY;
    $env['PYTHONUNBUFFERED'] = '1';
    $env['PYTHONIOENCODING'] = 'utf-8';
    $env['SPOTIT_LOW_VIS']   = defined('SPOTIT_DETECTOR_LOW_VIS') ? SPOTIT_DETECTOR_LOW_VIS : '0';
    if ($camera === 2) $env['SPOTIT_CAMERA'] = '2'; else unset($env['SPOTIT_CAMERA']);

    $cmd = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File '
         . escapeshellarg($root . '\\scripts\\launch_detector.ps1')
         . ' -Room ' . escapeshellarg(detector_clean_room($roomId))
         . ' -Root ' . escapeshellarg($root)
         . ' -Key '  . escapeshellarg(detector_clean_room($key))
         . ' -PidFile ' . escapeshellarg($pidFile)
         . ' -Python ' . escapeshellarg($python);
    // No pipes: anything PowerShell holds is inherited by the detector, and a
    // pipe would keep this request open until the detector exits.
    @unlink($pidFile);
    $proc = proc_open($cmd, [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
                      $pipes, $root, $env, ['bypass_shell' => true]);
    if (!is_resource($proc)) return ['ok' => false, 'message' => 'Windows refused to start the detector.'];
    proc_close($proc);                                   // waits for PowerShell only
    $out = trim((string)@file_get_contents($pidFile));
    @unlink($pidFile);
    $pid = ctype_digit($out) ? (int)$out : 0;
    $err = $pid ? '' : preg_replace('/^ERR\s*/', '', $out);
    if ($pid <= 0) return ['ok' => false, 'message' => 'Could not start the detector: ' . mb_substr($err ?: 'no process id returned', 0, 200)];

    detector_atomic_write(detector_proc_file($key), json_encode([
        'pid' => $pid, 'room_id' => $roomId, 'camera' => $camera,
        'started_at' => date('c'), 'started_by' => $_SESSION['user_id'] ?? null,
    ], JSON_PRETTY_PRINT));

    // A detector that dies on start-up (missing Python package, bad camera
    // password, ...) usually does so within a couple of seconds. Say so now
    // rather than leaving the switch on with nothing behind it.
    sleep(3);
    if (!detector_own_process($key)) {
        $why = detector_log_tail($key);
        if (stripos($why, "No module named") !== false) $why .= ' — run scripts\\install_python_packages.bat once on this PC.';
        return ['ok' => false, 'message' => detector_label($camera, $twoCams) . ' stopped right away. ' . ($why ?: 'See logs\\detector_' . $key . '.log.')];
    }
    return ['ok' => true, 'message' => detector_label($camera, $twoCams) . ' started. It shows Online once it has connected to the camera.'];
}

/** Stop one camera's detector, only if this website started it. */
function detector_stop(string $roomId, int $camera, bool $twoCams = false): array
{
    $key = detector_key($roomId, $camera);
    $own = detector_own_process($key);
    if (!$own) {
        if (detector_health($key)['online']) {
            return ['ok' => false, 'message' => detector_label($camera, $twoCams) . ' was started outside the website (a terminal window or the Windows service). Stop it there.'];
        }
        return ['ok' => true, 'message' => detector_label($camera, $twoCams) . ' is not running.'];
    }
    // Process ids are reused by Windows: make sure this one is still OUR
    // detector (its command line runs detector\main.py for this room) first.
    $cl = (string)@shell_exec('powershell.exe -NoProfile -NonInteractive -Command "(Get-CimInstance Win32_Process -Filter ProcessId=' . (int)$own['pid'] . ').CommandLine"');
    if (stripos($cl, 'detector\\main.py ' . detector_clean_room($roomId)) === false) {
        @unlink(detector_proc_file($key));
        return ['ok' => true, 'message' => detector_label($camera, $twoCams) . ' had already stopped.'];
    }
    @shell_exec('taskkill /PID ' . (int)$own['pid'] . ' /T /F 2>NUL');
    @unlink(detector_proc_file($key));
    // Forget the last heartbeat so the room reads Offline now, not 30 s later.
    detector_state_mutate($key, function (array $s) { unset($s['last_heartbeat']); return $s; });
    return ['ok' => true, 'message' => detector_label($camera, $twoCams) . ' stopped.'];
}
