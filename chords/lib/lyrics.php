<?php
declare(strict_types=1);

require_once __DIR__ . '/media.php';

/**
 * Lyrics via any OpenAI-compatible speech-to-text endpoint (OpenAI whisper-1, Groq, a self-hosted
 * faster-whisper server, ...). The audio is sent as a small mono MP3 (ffmpeg) or a mono WAV (browser-decoded
 * audio). The API key stays on the server.
 */
final class ChordLyrics
{
    /**
     * From an uploaded audio file, re-encoded by ffmpeg to a small mono MP3 (needs ffmpeg).
     * @return array<int,array{start:float,end:float,text:string,words:array}>
     */
    public static function transcribe(array $cfg, string $audioPath, string $workDir): array
    {
        $small = $workDir . DIRECTORY_SEPARATOR . 'lyrics.mp3';
        [$code] = chords_run([
            $cfg['ffmpeg'], '-nostdin', '-v', 'error', '-y', '-i', $audioPath,
            '-t', (string)(int)$cfg['max_seconds'], '-vn', '-ac', '1', '-ar', '16000', '-b:a', '32k', $small,
        ], 180);
        if ($code !== 0 || !is_file($small)) throw new RuntimeException('could not prepare the audio');
        try { return self::send($cfg, $small, 'audio/mpeg', 'audio.mp3'); }
        finally { @unlink($small); }
    }

    /**
     * From the 8 kHz mono audio the browser decoded (no ffmpeg needed): wrap it in a WAV header.
     * 8 kHz still carries the singing voice; it is just less crisp than 16 kHz.
     */
    public static function transcribePcm(array $cfg, string $pcm, string $workDir, int $sr = 8000): array
    {
        $wav = $workDir . DIRECTORY_SEPARATOR . 'lyrics.wav';
        if (file_put_contents($wav, self::wavFromPcm($pcm, $sr)) === false) throw new RuntimeException('could not prepare the audio');
        try { return self::send($cfg, $wav, 'audio/wav', 'audio.wav'); }
        finally { @unlink($wav); }
    }

    /** RIFF/WAVE header + 16-bit mono PCM samples. */
    public static function wavFromPcm(string $pcm, int $sr): string
    {
        $n = strlen($pcm);
        return 'RIFF' . pack('V', 36 + $n) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, $sr, $sr * 2, 2, 16)
             . 'data' . pack('V', $n) . $pcm;
    }

    private static function send(array $cfg, string $file, string $mime, string $name): array
    {
        if (filesize($file) > 24 * 1024 * 1024) throw new RuntimeException('the audio is too long for the transcription service');
        $fields = [
            'file' => new CURLFile($file, $mime, $name),
            'model' => $cfg['lyrics_model'],
            'response_format' => 'verbose_json',
            'timestamp_granularities[]' => 'word',
        ];
        if ($cfg['lyrics_language'] !== '') $fields['language'] = $cfg['lyrics_language'];

        $ch = curl_init($cfg['lyrics_api_url']);
        $opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['lyrics_api_key']],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 280,
        ];
        if ($cfg['curl_cainfo'] !== '') $opts[CURLOPT_CAINFO] = $cfg['curl_cainfo'];
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlErr = curl_errno($ch);
        curl_close($ch);

        // Never echo the provider's message: it can contain pieces of the API key.
        if ($body === false) throw new RuntimeException("the transcription service could not be reached (curl error $curlErr)");
        if ($http !== 200) throw new RuntimeException("the transcription service refused the request (HTTP $http)");
        $json = json_decode((string)$body, true);
        if (!is_array($json)) throw new RuntimeException('the transcription service sent an unreadable reply');

        return self::toLines(self::words($json));
    }

    /** @return array<int,array{w:string,start:float,end:float}> */
    public static function words(array $json): array
    {
        $raw = $json['words'] ?? [];
        if (!$raw && isset($json['segments'])) {
            foreach ($json['segments'] as $seg) foreach (($seg['words'] ?? []) as $w) $raw[] = $w;
        }
        $out = [];
        foreach ($raw as $w) {
            $text = trim((string)($w['word'] ?? $w['text'] ?? ''));
            if ($text === '' || !isset($w['start'], $w['end'])) continue;
            $out[] = ['w' => $text, 'start' => round((float)$w['start'], 3), 'end' => round((float)$w['end'], 3)];
        }
        return $out;
    }

    /**
     * Group words into lines: break at a pause of 0.8 s or more, after sentence-ending
     * punctuation, or when a line gets long.
     */
    public static function toLines(array $words): array
    {
        $lines = []; $cur = [];
        $flush = static function () use (&$lines, &$cur): void {
            if (!$cur) return;
            $lines[] = [
                'start' => $cur[0]['start'], 'end' => $cur[count($cur) - 1]['end'],
                'text' => implode(' ', array_column($cur, 'w')), 'words' => $cur,
            ];
            $cur = [];
        };
        foreach ($words as $i => $w) {
            if ($cur) {
                $prev = $cur[count($cur) - 1];
                $gap = $w['start'] - $prev['end'];
                $long = count($cur) >= 9 || ($w['end'] - $cur[0]['start']) > 7.0;
                if ($gap >= 0.8 || $long || preg_match('/[.!?]["\')]?$/u', $prev['w'])) $flush();
            }
            $cur[] = $w;
        }
        $flush();
        return $lines;
    }
}
