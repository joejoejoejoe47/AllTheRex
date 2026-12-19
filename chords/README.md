# Chord Finder

Upload an MP3 and get its chords, key and tempo, laid out as a chord sheet that follows the song as it plays. If a transcription service is set up, the lyrics are added with each chord over the word where it changes. Plain PHP 8, no Composer, no database. Lives at `/chords/`.

## What the server needs

Almost nothing. **The visitor's browser decodes the MP3** (Web Audio API), turns it into small mono 8 kHz audio (about 1 MB per minute) and uploads that, so the server never has to decode MP3s and **ffmpeg is not required**. PHP only needs to be able to run the analysis:

| Need | Why | If it is missing |
| --- | --- | --- |
| ~512 MB `memory_limit`, 300 s `max_execution_time` | Set by `.user.ini` in this folder. Plesk → PHP Settings can set the same values. | Long songs may fail. |
| PHP `curl` extension | Only for lyrics. | The lyrics option is hidden. |
| ffmpeg (optional) | Fallback for the rare file a browser cannot decode (some M4A/FLAC/OGG in some browsers). | Those files get a clear "could not read that file" message. |

Check `/chords/api.php?action=config`: `"ffmpeg":false` is fine. `ffmpeg_status` says why it is unavailable (`not_found` or `proc_open_disabled`).

### ffmpeg (optional fallback)
1. Put `ffmpeg.exe` somewhere **outside the web root** (for example `C:\ffmpeg\bin\ffmpeg.exe`). It is about 100 MB, so it is deliberately not in Git.
2. Copy `config.sample.php` to `config.php` (Plesk → Files, not Git) and set `'ffmpeg' => 'C:\\ffmpeg\\bin\\ffmpeg.exe'`.
3. PHP's `disable_functions` must not include `proc_open`. The IIS/PHP user needs permission to run the file.

### Lyrics (optional)
Lyrics use any OpenAI-compatible speech-to-text endpoint (OpenAI `whisper-1`, Groq, a self-hosted server). **The song audio is sent to that provider**, and the page says so next to the checkbox. To turn it on, put the key in `config.php`:

```php
return ['lyrics_api_key' => 'sk-...'];
```

Leave the key empty and lyrics are off. The song is sent as a mono WAV (or, with ffmpeg, a small MP3). The key stays on the server and is never sent to the browser or shown in error messages. If PHP on Windows cannot verify HTTPS certificates, set `curl_cainfo` to a `cacert.pem` path.

## How it works

- `lib/analyzer.php`: the analysis, in stages.
  1. FFT to a per-semitone spectrum (C2-C6), tuning-corrected, with the noise floor (drums, hiss, overtones) subtracted.
  2. Beat tracking, so a chord is decided once per beat instead of every fraction of a second.
  3. Each beat is matched to major and minor chords, with extra weight on the bass note, then Viterbi-smoothed. Changes are cheap on the beats where chords usually change (the downbeat) and costly in between, which stops a melody note from flipping the chord for one beat.
  4. Each stretch of one chord is then labelled as a plain triad, 7th, maj7, sus2, sus4 or dim from how loud those extra notes are over the whole stretch.
  5. Key (Krumhansl-Kessler, with relative major/minor settled by the chords) and tempo (from the beat spacing), and the chord-over-lyric sheet builder.
  Every threshold is in `ChordAnalyzer::$tune` at the top of the file.
- `lib/fft.php`: radix-2 FFT. Two audio frames share one transform.
- `lib/media.php`: settings, the optional ffmpeg fallback (run without a shell), and cleanup.
- `lib/lyrics.php`: the transcription client and line grouping.
- `api.php`: `config`, `upload`, `run`, `status`. The browser calls `run` and polls `status` at the same time to show progress; if the `run` connection drops, polling still returns the result.
- `index.html`: the whole page, no build step.

Uploaded audio is deleted as soon as the analysis finishes. Only the JSON result is kept, for one hour, in the system temp folder (`tmp_dir` to change).

## Settings (`config.php`, all optional)

`ffmpeg`, `max_upload_mb` (25; keep under IIS's ~28 MB request limit), `max_seconds` (600, only the first 10 minutes are analyzed), `tmp_dir`, `jobs_per_hour_per_ip` (8), `job_ttl_seconds`, `lyrics_api_key`, `lyrics_api_url`, `lyrics_model`, `lyrics_language`, `curl_cainfo`. The lyrics key can also come from the `CHORDS_LYRICS_API_KEY` environment variable.

## Tests

`php chords/tests/run.php` builds a synthetic C - Am - F - G song and checks chords, timing, key, tempo, detuned and transposed audio, flat spelling, error cases, the lyric alignment and the WAV wrapper. It needs neither ffmpeg nor a web server.

## Limits worth knowing

- Chords come from audio analysis, not from the sheet music. Expect misses on busy mixes, inversions and heavy distortion; clean guitar and piano songs with a clear bass line do best. By default the app may label a chord as a 7th or sus when the extra note was really the melody; tick **Major and minor chords only** for plainer, steadier results.
- Accuracy was measured on synthetic band-style songs (drums, bass, melody, chords changing every one or two beats): about 80% of the time exactly right and about 88% right on the root. Real recordings are harder, so treat the result as a strong starting point and let your ear correct it.
- Songs with no steady beat (rubato piano, live tempo drift) fall back to a fixed grid and are less accurate.
- A major key and its relative minor use the same notes, so the key name can come out as the relative key when a progression is ambiguous (Am F C G could be A minor or C major).
- Lyrics are a transcription of the full mix and will be wrong in places.
- Analysis takes a few seconds for a normal song. IIS FastCGI has its own request timeouts (about 90 s by default); lyrics are the slow part because they wait on the provider.
