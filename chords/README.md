# Chord Finder

Upload an MP3 and get its chords, key and tempo, laid out as a chord sheet that follows the song as it plays. If a transcription service is set up, the lyrics are added with each chord over the word where it changes. Plain PHP 8, no Composer, no database. Lives at `/chords/`.

## What the server needs

| Need | Why | If it is missing |
| --- | --- | --- |
| **ffmpeg** | Decodes MP3/M4A/etc. to raw audio. PHP cannot decode MP3 itself. | The page says audio decoding is not set up. |
| `proc_open` allowed in PHP | Used to run ffmpeg (no shell involved). | Same message. Check `disable_functions` in Plesk → PHP Settings. |
| PHP `curl` extension | Only for lyrics. | The lyrics option is hidden. |
| ~512 MB `memory_limit`, 300 s `max_execution_time` | Set by `.user.ini` in this folder. | Plesk → PHP Settings can set the same values. |

### Install ffmpeg on the Windows/Plesk server
1. Download a Windows build from https://ffmpeg.org/download.html (the "essentials" zip is enough).
2. Put `ffmpeg.exe` somewhere **outside the web root** (for example `C:\ffmpeg\bin\ffmpeg.exe`). It is about 100 MB, so it is deliberately not in Git.
3. Copy `config.sample.php` to `config.php` (Plesk → Files, not Git) and set `'ffmpeg' => 'C:\\ffmpeg\\bin\\ffmpeg.exe'`.
4. Open `/chords/api.php?action=config`. You want `"ffmpeg":true`.

If the site is on shared hosting where you cannot place an executable, this app cannot decode MP3s there.

### Lyrics (optional)
Lyrics use any OpenAI-compatible speech-to-text endpoint (OpenAI `whisper-1`, Groq, a self-hosted server). **The song audio is sent to that provider**, and the page says so next to the checkbox. To turn it on, put the key in `config.php`:

```php
return ['lyrics_api_key' => 'sk-...'];
```

Leave the key empty and lyrics are off. The key stays on the server and is never sent to the browser or shown in error messages. If PHP on Windows cannot verify HTTPS certificates, set `curl_cainfo` to a `cacert.pem` path.

## How it works

- `lib/analyzer.php`: FFT chromagram with tuning correction, chord template matching (major, minor, 7, maj7, m7, sus2, sus4, dim), Viterbi smoothing, key (Krumhansl-Kessler) and tempo (onset autocorrelation), and the chord-over-lyric sheet builder.
- `lib/fft.php`: radix-2 FFT. Two audio frames share one transform.
- `lib/media.php`: settings, running ffmpeg without a shell, and cleanup.
- `lib/lyrics.php`: the transcription client and line grouping.
- `api.php`: `config`, `upload`, `run`, `status`. The browser calls `run` and polls `status` at the same time to show progress; if the `run` connection drops, polling still returns the result.
- `index.html`: the whole page, no build step.

Uploaded audio is deleted as soon as the analysis finishes. Only the JSON result is kept, for one hour, in the system temp folder (`tmp_dir` to change).

## Settings (`config.php`, all optional)

`ffmpeg`, `max_upload_mb` (25; keep under IIS's ~28 MB request limit), `max_seconds` (600, only the first 10 minutes are analyzed), `tmp_dir`, `jobs_per_hour_per_ip` (8), `job_ttl_seconds`, `lyrics_api_key`, `lyrics_api_url`, `lyrics_model`, `lyrics_language`, `curl_cainfo`. The lyrics key can also come from the `CHORDS_LYRICS_API_KEY` environment variable.

## Tests

`php chords/tests/run.php` builds a synthetic C - Am - F - G song and checks chords, timing, key, tempo, detuned and transposed audio, flat spelling, error cases and the lyric alignment. It needs neither ffmpeg nor a web server.

## Limits worth knowing

- Chords come from audio analysis. Expect misses on busy mixes, inversions, and heavy distortion; clean guitar and piano songs do best.
- Lyrics are a transcription of the full mix and will be wrong in places.
- Analysis takes a few seconds for a normal song. IIS FastCGI has its own request timeouts (about 90 s by default); lyrics are the slow part because they wait on the provider.
