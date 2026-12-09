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

$id = strtolower(isset($_GET["id"]) ? (string) $_GET["id"] : "");
if (!preg_match("/^[a-f0-9-]{36}$/", $id)) {
  http_response_code(400);
  header("Content-Type: application/json");
  echo json_encode(["error" => "bad id"]);
  exit;
}
$file = morse_media_dir() . DIRECTORY_SEPARATOR . $id . ".bin";
$kind = morse_media_dir() . DIRECTORY_SEPARATOR . $id . ".type";

if ($_SERVER["REQUEST_METHOD"] === "GET") {
  $have = is_file($file) && is_file($kind);
  if (isset($_GET["has"])) {
    header("Content-Type: application/json");
    header("Cache-Control: no-store");
    if (!$have) http_response_code(404);
    echo json_encode(["has" => $have]);
    exit;
  }
  $type = $have ? trim((string) file_get_contents($kind)) : "";
  if (!$have || !in_array($type, morse_media_types(), true)) {
    http_response_code(404);
    header("Content-Type: application/json");
    echo json_encode(["error" => "missing"]);
    exit;
  }
  header("Content-Type: " . $type);
  header("Content-Length: " . filesize($file));
  header("Cache-Control: public, max-age=31536000, immutable");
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
if (is_file($file) && is_file($kind)) {
  echo json_encode(["ok" => true, "id" => $id]);
  exit;
}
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
