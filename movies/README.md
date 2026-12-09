# Morse Studios (`/movies`)

Films and live games for AllTheRex, served at `https://alltherex.com/movies/`.
Plain PHP 8, the same way `/chess` and `/goblin` are mounted. No Node process on the server.

The shelf ships empty. Posters and films show up only after a real title is added. Games Live already lists the Morse games that live on this site.

## Local preview

From the repo root, with PHP 8.1+ (pdo_sqlite, mbstring):

```
php -S 127.0.0.1:8877 -t . movies/dev-router.php
```

Open http://127.0.0.1:8877/movies/

With no root `config.php`, accounts are stored in `movies/data/accounts.sqlite` (gitignored). On the server, `config.php` at the site root is the AllTheRex database, and a Morse Studios sign-in is that same account (`rexsid` cookie, path `/`).

```
php movies/tests/run.php
```

## Accounts and the shelf desk

Create an account on `/movies/register` or sign in with an existing AllTheRex email and password. Watching a film, the house lamp, and Games Live ask you to sign in. The house page, trailers, and the games search stay open.

The shelf desk (`/movies/admin`) is limited to the AllTheRex display name **MasterGus**, plus any addresses listed in `movies/config.php`.

```
cp movies/config.sample.php movies/config.php
```

`movies/config.php` is gitignored. Do not put a stream key in it.

Saving from the desk writes `movies/data/studio.json` on the server. That file is gitignored and the deploy does not upload or delete `movies/data/`, so a later git pull does not wipe the shelf.

You can also POST JSON as the signed-in owner (CSRF header) or with the booth token:

```
curl -X POST https://alltherex.com/movies/api/catalog \
  -H "Authorization: Bearer $MORSE_BOOTH_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"title":"Evening signal","description":"One line about the film.","trailerUrl":"https://www.youtube.com/watch?v=VIDEO_ID","videoUrl":"https://customer-example.cloudflarestream.com/UID/manifest/video.m3u8","live":false}'
```

Fields: `title`, `description`, `poster`, `backdrop`, `trailerUrl`, `videoUrl`, `live`, `featured`. Links must be `https://` public playback or image URLs. To change a title, send its `slug`. To remove one, send `{"delete":true,"slug":"evening-signal"}`.

## Connect a camera

The website does not ingest a camera. Plesk PHP cannot hold an RTMP or WHIP session. Stream from OBS (or the camera’s own app) to a provider, then paste the **public watch URL** into the shelf desk → Live lamp.

Never paste the stream key, an `rtmp://` address, or a URL with `stream_key`, `password`, or `api_key` into the desk, into `catalog.json`, or into git. The form rejects those. The key stays in OBS.

### YouTube Live

1. YouTube Studio → Go live → Stream. Copy the stream key into OBS only: Settings → Stream → Service: YouTube → Stream key.
2. Start streaming in OBS. YouTube gives you a public watch URL such as `https://www.youtube.com/watch?v=…` or `https://www.youtube.com/live/…`.
3. Sign in as the house account → `/movies/admin` → Live lamp. Paste that watch URL, set a headline, tick **On air**, save.
4. Viewers open `/movies/live` after they sign in.

### Twitch

1. Twitch → Creator Dashboard → Settings → Stream. Put the stream key in OBS only (Service: Twitch).
2. Paste the public channel URL, `https://www.twitch.tv/yourchannel`, into the Live lamp playback field and tick **On air**.

### HLS — Cloudflare Stream, Mux, or any packager

1. In the provider, create a live input. It will show an RTMP or WHIP endpoint and a stream key. Those go in OBS (Settings → Stream → Custom, or the WHIP output). They do not go in this repo.
2. Copy the **playback** URL. It usually ends in `.m3u8` (Mux: `https://stream.mux.com/PLAYBACK_ID.m3u8`, Cloudflare: `…/manifest/video.m3u8`). An iframe URL from the provider is also fine.
3. Paste it into the Live lamp field and tick **On air**. The player uses HLS when the browser cannot play `.m3u8` by itself.

A Games Live board can use its own camera URL (shelf desk → Game cameras). If that box is empty and the house lamp is on air, the board shows the house camera beside the 3D picture.

## Narration

Two pieces, both optional:

1. **Audio URL** (shelf desk → Narrator). An `https` link to an Icecast mount, an HLS audio playlist, or an mp3/m4a file. Every viewer gets an audio player in the narrator slot. Point OBS or the assistant at that mount; do not put a publishing password in the URL.
2. **Booth line.** The lower third on a Games Live board. The house account can type it on the broadcast page. An assistant can post it:

```
curl -X POST https://alltherex.com/movies/api/cue \
  -H "Authorization: Bearer $MORSE_BOOTH_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"text":"White has an open file."}'
```

Set `narration_token` in `movies/config.php` to 16 or more random characters. The token is the secret. It is not the stream key, and it is not committed.

On the house account’s own browser, **Speak on this computer** uses the browser speech synthesizer for new booth lines, so an assistant driving that machine can be heard in the room. Other viewers read the lower third and hear the audio URL if one is set. They do not all speak the line.

## Games Live board

Morse Chess and Morse Chess Legendary read the latest active row in the Morse Chess `games` table (names, position, last move) when `chess/app/.env` is already on the server for Morse Chess. Morse Football reads `football_games`. This app only reads those tables. It does not copy the database password into `movies/`.

If that database is not configured, or nobody is in a live game, the 3D board stays on the opening position and the bug says Standby. ComboCraft has no shared board feed; its picture is the booth set.

Add another game by appending an object to `movies/games.json` (`slug`, `name`, `blurb`, `href`, `kind` of `chess` | `football` | `craft` | `path` | `disc`, `state` of `chess` | `football` | `none`).

## What gets deployed

`.github/workflows/deploy-movies.yml` uploads `movies/` to Plesk when this folder lands on `main`. It does not upload `config.php` or `movies/data/`. Merging is what publishes it. Nothing in this setup starts that upload by itself.

The 3D board uses Three.js (MIT) from `assets/vendor/three.module.js`. HLS playback uses hls.js (Apache-2.0) from `assets/vendor/hls.min.js`.
