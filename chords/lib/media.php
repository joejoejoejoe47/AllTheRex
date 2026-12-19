<?php
declare(strict_types=1);

/** Settings: defaults, overridden by chords/config.php (git-ignored) if it exists. */
function chords_config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $cfg = [
        'ffmpeg'              => 'ffmpeg',                 // full path, e.g. C:\\ffmpeg\\bin\\ffmpeg.exe
        'max_upload_mb'       => 25,
        'max_seconds'         => 600,                      // only the first 10 minutes are analyzed
        'tmp_dir'             => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'alltherex-chords',
        'jobs_per_hour_per_ip' => 8,
        'job_ttl_seconds'     => 3600,
        // Lyrics: any OpenAI-compatible /audio/transcriptions endpoint. Leave the key empty to turn lyrics off.
        'lyrics_api_key'      => (string)(getenv('CHORDS_LYRICS_API_KEY') ?: ''),
        'lyrics_api_url'      => 'https://api.openai.com/v1/audio/transcriptions',
        'lyrics_model'        => 'whisper-1',
        'lyrics_language'     => '',                       // e.g. 'en'; empty = auto-detect
        'curl_cainfo'         => '',                       // path to cacert.pem if PHP on Windows cannot verify HTTPS
    ];
    $file = __DIR__ . '/../config.php';
    if (is_file($file)) {
        $over = require $file;
        if (is_array($over)) $cfg = array_replace($cfg, $over);
    }
    return $cfg;
}

function chords_lyrics_enabled(array $cfg): bool
{
    return $cfg['lyrics_api_key'] !== '' && function_exists('curl_init');
}

/**
 * Run a program without a shell (safe on Windows and Linux), with a time limit.
 * @return array{0:int,1:string} exit code and stderr
 */
function chords_run(array $cmd, int $timeout = 180): array
{
    if (!function_exists('proc_open')) {
        return [127, 'proc_open is disabled in this PHP configuration'];
    }
    $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) return [127, 'could not start ' . $cmd[0]];
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $err = '';
    $deadline = microtime(true) + $timeout;
    while (true) {
        stream_get_contents($pipes[1]);
        $err .= (string)stream_get_contents($pipes[2]);
        if (strlen($err) > 20000) $err = substr($err, -20000);
        $st = proc_get_status($proc);
        if (!$st['running']) { $code = $st['exitcode']; break; }
        if (microtime(true) > $deadline) {
            proc_terminate($proc);
            $code = 124; $err .= "\ntimed out after {$timeout}s";
            break;
        }
        usleep(40000);
    }
    $err .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $closed = proc_close($proc);
    if (!isset($code) || $code === -1) $code = $closed;
    return [$code, $err];
}

function chords_ffmpeg_ok(array $cfg): bool
{
    return chords_ffmpeg_status($cfg) === 'ok';
}

/** 'ok', 'proc_open_disabled' or 'not_found' (not found, not runnable, or not on the PATH PHP sees). */
function chords_ffmpeg_status(array $cfg): string
{
    static $cache = [];
    $key = (string)$cfg['ffmpeg'];
    if (isset($cache[$key])) return $cache[$key];
    if (!function_exists('proc_open')) return $cache[$key] = 'proc_open_disabled';
    [$code] = chords_run([$cfg['ffmpeg'], '-version'], 10);
    return $cache[$key] = ($code === 0 ? 'ok' : 'not_found');
}

/** Decode any audio file to mono 8 kHz s16le and return it as a string. */
function chords_decode_pcm(array $cfg, string $in, string $rawOut): string
{
    [$code, $err] = chords_run([
        $cfg['ffmpeg'], '-nostdin', '-v', 'error', '-y', '-i', $in,
        '-t', (string)(int)$cfg['max_seconds'], '-vn', '-ac', '1', '-ar', '8000', '-f', 's16le', $rawOut,
    ], 180);
    if ($code !== 0 || !is_file($rawOut) || filesize($rawOut) < 2) {
        @unlink($rawOut);
        if (stripos($err, 'could not start') !== false || $code === 127) {
            throw new RuntimeException('Audio decoding is not set up on this server (ffmpeg was not found).');
        }
        throw new RuntimeException('That file could not be read as audio. Try another MP3.');
    }
    $pcm = (string)file_get_contents($rawOut);
    @unlink($rawOut);
    return $pcm;
}

function chords_rm_dir(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $dir . DIRECTORY_SEPARATOR . $f;
        is_dir($p) ? chords_rm_dir($p) : @unlink($p);
    }
    @rmdir($dir);
}
