<?php
declare(strict_types=1);
/**
 * Chord Finder API (JSON).
 *   GET  api.php?action=config            what this server can do
 *   POST api.php?action=upload  (file)    store the upload, returns {job_id}
 *   POST api.php?action=run     (job_id, lyrics, simple)   analyze; returns when finished
 *   GET  api.php?action=status&job=ID     progress, and the result once done
 * The browser calls `run` and polls `status` at the same time to show progress.
 */
require __DIR__ . '/lib/media.php';
require __DIR__ . '/lib/analyzer.php';
require __DIR__ . '/lib/lyrics.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
@ini_set('memory_limit', '512M');
@ini_set('display_errors', '0');

$cfg = chords_config();
$jobsDir = $cfg['tmp_dir'] . DIRECTORY_SEPARATOR . 'jobs';

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400): never { out(['error' => $msg], $code); }

function job_path(string $jobsDir, string $id): string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) fail('That analysis could not be found. Upload the file again.', 404);
    return $jobsDir . DIRECTORY_SEPARATOR . $id;
}
function job_read(string $dir): ?array
{
    $f = $dir . DIRECTORY_SEPARATOR . 'job.json';
    if (!is_file($f)) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : null;
}
function job_write(string $dir, array $job): void
{
    $job['updated'] = time();
    @file_put_contents($dir . DIRECTORY_SEPARATOR . 'job.json', json_encode($job), LOCK_EX);
}
function public_job(array $job): array
{
    $o = ['status' => $job['status'], 'stage' => $job['stage'] ?? '', 'progress' => $job['progress'] ?? 0,
          'filename' => $job['filename'] ?? ''];
    if ($job['status'] === 'error') $o['error'] = $job['error'] ?? 'The analysis failed.';
    if ($job['status'] === 'done') $o['result'] = $job['result'];
    return $o;
}

/** Delete finished or abandoned jobs. */
function sweep(string $jobsDir, int $ttl): void
{
    foreach (glob($jobsDir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $d) {
        if (filemtime($d) < time() - $ttl) chords_rm_dir($d);
    }
}

/** Allow each visitor a handful of analyses per hour; the work is CPU heavy. */
function rate_limited(array $cfg): bool
{
    $dir = $cfg['tmp_dir'] . DIRECTORY_SEPARATOR . 'rate';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $f = $dir . DIRECTORY_SEPARATOR . sha1((string)($_SERVER['REMOTE_ADDR'] ?? 'x')) . '.json';
    $fh = @fopen($f, 'c+');
    if (!$fh) return false;
    flock($fh, LOCK_EX);
    $times = json_decode((string)stream_get_contents($fh), true);
    $times = array_values(array_filter(is_array($times) ? $times : [], fn($t) => $t > time() - 3600));
    $limited = count($times) >= (int)$cfg['jobs_per_hour_per_ip'];
    if (!$limited) $times[] = time();
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($times));
    flock($fh, LOCK_UN); fclose($fh);
    return $limited;
}

$action = $_GET['action'] ?? '';

if ($action === 'config') {
    $ff = chords_ffmpeg_status($cfg);
    $lyrics = chords_lyrics_enabled($cfg);
    out([
        'ffmpeg' => $ff === 'ok',
        'ffmpeg_status' => $ff,          // ok | proc_open_disabled | not_found. Optional: browsers decode MP3 themselves.
        'lyrics' => $lyrics,
        'lyrics_host' => $lyrics ? (parse_url($cfg['lyrics_api_url'], PHP_URL_HOST) ?: '') : '',
        'max_mb' => (int)$cfg['max_upload_mb'],
        'max_seconds' => (int)$cfg['max_seconds'],
    ]);
}

if ($action === 'upload') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Use POST.', 405);
    if (empty($_FILES['file'])) {
        fail('The file did not arrive. It may be over the ' . (int)$cfg['max_upload_mb'] . ' MB limit.', 413);
    }
    $f = $_FILES['file'];
    if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
        fail('That file is over the upload limit of ' . (int)$cfg['max_upload_mb'] . ' MB.', 413);
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) fail('The upload failed. Try again.');
    if ($f['size'] > $cfg['max_upload_mb'] * 1048576) fail('That file is over ' . (int)$cfg['max_upload_mb'] . ' MB. Upload a smaller file.', 413);
    // 'pcm8k' = the browser already decoded the song to mono 16-bit 8 kHz samples; no ffmpeg needed.
    $isPcm = ($_POST['format'] ?? '') === 'pcm8k';
    if ($isPcm) {
        $ext = 'pcm';
        $maxBytes = ((int)$cfg['max_seconds'] + 2) * ChordAnalyzer::SR * 2;
        if ($f['size'] > $maxBytes) fail('That song is too long. Only the first ' . (int)($cfg['max_seconds'] / 60) . ' minutes can be analyzed.', 413);
        if ($f['size'] < 2 || $f['size'] % 2 !== 0) fail('The audio did not arrive intact. Try again.');
    } else {
        $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['mp3', 'wav', 'm4a', 'flac', 'ogg'], true)) fail('Upload an MP3, WAV, M4A, FLAC or OGG file.');
        if (!chords_ffmpeg_ok($cfg)) fail('This server cannot read that file type directly. Use a current browser (Chrome, Edge, Firefox or Safari) and try again, or ask the site owner to install ffmpeg.', 503);
    }
    if (rate_limited($cfg)) fail('You have reached the limit of ' . (int)$cfg['jobs_per_hour_per_ip'] . ' analyses per hour. Try again later.', 429);

    if (!is_dir($jobsDir) && !@mkdir($jobsDir, 0700, true)) fail('The server could not create its work folder.', 500);
    sweep($jobsDir, (int)$cfg['job_ttl_seconds']);
    $id = bin2hex(random_bytes(16));
    $dir = $jobsDir . DIRECTORY_SEPARATOR . $id;
    if (!@mkdir($dir, 0700)) fail('The server could not create its work folder.', 500);
    if (!move_uploaded_file($f['tmp_name'], $dir . DIRECTORY_SEPARATOR . 'upload.' . $ext)) {
        chords_rm_dir($dir);
        fail('The server could not store the upload.', 500);
    }
    job_write($dir, ['status' => 'queued', 'stage' => 'Waiting to start', 'progress' => 0.02,
                     'filename' => mb_substr(basename((string)$f['name']), 0, 150), 'ext' => $ext, 'created' => time()]);
    out(['job_id' => $id]);
}

if ($action === 'status') {
    $dir = job_path($jobsDir, (string)($_GET['job'] ?? ''));
    $job = job_read($dir);
    if (!$job) fail('That analysis has expired. Upload the file again.', 404);
    out(public_job($job));
}

if ($action === 'run') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Use POST.', 405);
    $dir = job_path($jobsDir, (string)($_POST['job_id'] ?? ''));
    $job = job_read($dir);
    if (!$job) fail('That analysis has expired. Upload the file again.', 404);
    if ($job['status'] !== 'queued') out(public_job($job));        // already running or finished

    ignore_user_abort(true);          // keep going if the browser disconnects; it can poll `status`
    @set_time_limit(300);
    $wantLyrics = filter_var($_POST['lyrics'] ?? '0', FILTER_VALIDATE_BOOLEAN) && chords_lyrics_enabled($cfg);
    $extended = !filter_var($_POST['simple'] ?? '0', FILTER_VALIDATE_BOOLEAN);

    $job['status'] = 'running';
    
    $progress = function (string $stage, float $frac) use (&$job, $dir): void {
        $job['stage'] = $stage; $job['progress'] = round($frac, 2);
        job_write($dir, $job);
    };
    $audio = $dir . DIRECTORY_SEPARATOR . 'upload.' . $job['ext'];
    try {
        $progress('Reading audio', 0.08);
        $pcm = $job['ext'] === 'pcm'
            ? (string)file_get_contents($audio)
            : chords_decode_pcm($cfg, $audio, $dir . DIRECTORY_SEPARATOR . 'audio.raw');
        $result = ChordAnalyzer::analyzePcm($pcm, ChordAnalyzer::SR, $extended, $progress);

        $lyrics = []; $lyricsError = null;
        if ($wantLyrics) {
            $progress('Transcribing lyrics', 0.95);
            try {
                $lyrics = $job['ext'] === 'pcm'
                    ? ChordLyrics::transcribePcm($cfg, $pcm, $dir, ChordAnalyzer::SR)
                    : ChordLyrics::transcribe($cfg, $audio, $dir);
            }
            catch (Throwable $e) { $lyricsError = 'Lyrics could not be transcribed: ' . $e->getMessage() . '.'; }
        }
        unset($pcm);
        $result['lyrics'] = $lyrics;
        $result['lyrics_error'] = $lyricsError;
        $result['sheet'] = ChordAnalyzer::buildSheet($result['chords'], $lyrics);

        $job['status'] = 'done'; $job['stage'] = 'Done'; $job['progress'] = 1.0; $job['result'] = $result;
    } catch (RuntimeException $e) {
        $job['status'] = 'error'; $job['error'] = $e->getMessage();
    } catch (Throwable $e) {
        error_log('chords: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        $job['status'] = 'error';
        $job['error'] = 'The analysis failed. Try another file, or turn off lyrics and try again.';
    }
    // The audio is never kept.
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        if (basename($f) !== 'job.json') @unlink($f);
    }
    job_write($dir, $job);
    out(public_job($job));
}

fail('Unknown request.', 404);
