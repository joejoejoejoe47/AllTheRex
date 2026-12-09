<?php
// Morse Studios media: stores each image/sound/clip once under its id so a project
// and its published page can point at it by URL instead of carrying it inline.
header("X-Content-Type-Options: nosniff");

function morse_media_dir() {
  $dir = rtrim(sys_get_temp_dir(), "\\/") . DIRECTORY_SEPARATOR . "morse-media";
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir;
}

function morse_media_types() {
  return [
    "image/jpeg", "image/png", "image/webp", "image/gif",
    "video/mp4", "video/webm", "video/quicktime",
    "audio/mpeg", "audio/mp4", "audio/wav", "audio/x-wav", "audio/ogg", "audio/webm", "audio/aac", "audio/x-m4a",
  ];
}

// Ids come as ?id=<uuid> or as a path, /studios/media.php/<uuid>.jpg (".t.jpg" = small preview),
// which lets Cloudflare cache the file at the edge.
$id = strtolower(isset($_GET["id"]) ? (string) $_GET["id"] : "");
$thumb = isset($_GET["t"]);
if ($id === "" && preg_match("~media\\.php/([a-fA-F0-9-]{36})(\\.t)?\\.[a-z0-9]+~", (isset($_SERVER["REQUEST_URI"]) ? $_SERVER["REQUEST_URI"] : "") . " media.php" . (isset($_SERVER["PATH_INFO"]) ? $_SERVER["PATH_INFO"] : "") . " media.php" . (isset($_SERVER["ORIG_PATH_INFO"]) ? $_SERVER["ORIG_PATH_INFO"] : ""), $m)) {
  $id = strtolower($m[1]);
  $thumb = !empty($m[2]);
}
if (!preg_match("/^[a-f0-9-]{36}$/", $id)) {
  http_response_code(400);
  header("Content-Type: application/json");
  echo json_encode(["error" => "bad id"]);
  exit;
}
// Files live in subfolders by the first two characters of the id (keeps folders small at 100k+).
// Older files sit directly in morse-media and are still read from there.
$shard = morse_media_dir() . DIRECTORY_SEPARATOR . substr($id, 0, 2);
$base = $shard . DIRECTORY_SEPARATOR . $id;
if (!is_file($base . ".bin") && is_file(morse_media_dir() . DIRECTORY_SEPARATOR . $id . ".bin")) $base = morse_media_dir() . DIRECTORY_SEPARATOR . $id;
$file = $base . ".bin";
$kind = $base . ".type";
$tfile = $shard . DIRECTORY_SEPARATOR . $id . ".t.bin";
$tkind = $shard . DIRECTORY_SEPARATOR . $id . ".t.type";

if ($_SERVER["REQUEST_METHOD"] === "GET") {
  $have = is_file($file) && is_file($kind);
  if (isset($_GET["has"])) {
    header("Content-Type: application/json");
    header("Cache-Control: no-store");
    if (!$have) http_response_code(404);
    echo json_encode(["has" => $have]);
    exit;
  }
  $cache = "public, max-age=31536000, immutable";
  if ($thumb) {
    if (is_file($tfile) && is_file($tkind)) {
      $file = $tfile;
      $kind = $tkind;
    } elseif ($have) {
      $cache = "public, max-age=600"; // no preview yet: send the full image, but not for a year
    }
  }
  $type = $have ? trim((string) file_get_contents($kind)) : "";
  if (!$have || !in_array($type, morse_media_types(), true)) {
    http_response_code(404);
    header("Cache-Control: no-store");
    header("Content-Type: application/json");
    echo json_encode(["error" => "missing"]);
    exit;
  }
  header("Content-Type: " . $type);
  header("Content-Length: " . filesize($file));
  header("Cache-Control: " . $cache);
  readfile($file);
  exit;
}

header("Content-Type: application/json");
header("Cache-Control: no-store");
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
  http_response_code(405);
  echo json_encode(["error" => "post"]);
  exit;
}
$type = strtolower(trim(explode(";", isset($_SERVER["CONTENT_TYPE"]) ? $_SERVER["CONTENT_TYPE"] : "")[0]));
if (!in_array($type, morse_media_types(), true)) {
  http_response_code(415);
  echo json_encode(["error" => "type"]);
  exit;
}
if ($thumb) {
  // small preview for grids; only images, only after the full file exists
  if (strpos($type, "image/") !== 0 || !is_file($file)) {
    http_response_code(400);
    echo json_encode(["error" => "preview"]);
    exit;
  }
  $file = $tfile;
  $kind = $tkind;
}
if (is_file($file) && is_file($kind)) {
  echo json_encode(["ok" => true, "id" => $id]);
  exit;
}
if (!is_dir($shard)) @mkdir($shard, 0777, true);
$raw = file_get_contents("php://input");
if ($raw === false || $raw === "" || strlen($raw) > 7600000) {
  http_response_code(413);
  echo json_encode(["error" => "too big"]);
  exit;
}
if (@file_put_contents($file, $raw) === false || @file_put_contents($kind, $type) === false) {
  http_response_code(500);
  echo json_encode(["error" => "save"]);
  exit;
}
echo json_encode(["ok" => true, "id" => $id]);
