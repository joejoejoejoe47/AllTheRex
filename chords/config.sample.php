<?php
/**
 * Optional. Copy to config.php (same folder) to change a setting.
 * config.php is git-ignored; create it on the server with Plesk -> Files, not through Git.
 * Anything you leave out keeps its default (see chords_config() in lib/media.php).
 */
return [
    // Full path to ffmpeg if it is not on the server's PATH. Required: it decodes the MP3.
    // 'ffmpeg' => 'C:\\ffmpeg\\bin\\ffmpeg.exe',

    // Largest upload in MB. Keep it under the IIS limit (about 28 MB) unless you also raise
    // maxAllowedContentLength in web.config, and under upload_max_filesize in .user.ini.
    // 'max_upload_mb' => 25,

    // Lyrics are optional. They use an OpenAI-compatible speech-to-text API, so the song audio is
    // sent to that provider. Leave the key empty and the lyrics option is hidden from the page.
    'lyrics_api_key'  => '',
    // 'lyrics_api_url'  => 'https://api.openai.com/v1/audio/transcriptions',
    // 'lyrics_model'    => 'whisper-1',
    // 'lyrics_language' => 'en',      // empty = detect automatically

    // Visitors per IP per hour (analysis is CPU heavy).
    // 'jobs_per_hour_per_ip' => 8,

    // If PHP on Windows cannot verify HTTPS certificates, point this at a cacert.pem file.
    // 'curl_cainfo' => 'C:\\php\\extras\\ssl\\cacert.pem',
];
