<?php
declare(strict_types=1);

require_once __DIR__ . '/media.php';

/**
 * Lyrics via any OpenAI-compatible speech-to-text endpoint (OpenAI whisper-1, Groq, a self-hosted
 * faster-whisper server, ...). The audio is re-encoded to a small mono MP3 first, so the upload to
 * the provider is a few MB. The API key stays on the server.
 */
final class ChordLyrics
{
    /**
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
        if (filesize($small) > 24 * 1024 * 1024) { @unlink($small); throw new RuntimeException('the audio is too long for the transcription service'); }

        $fields = [
            'file' => new CURLFile($small, 'audio/mpeg', 'audio.mp3'),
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
        @unlink($small);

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
