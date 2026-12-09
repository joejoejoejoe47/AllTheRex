<?php
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Cache-Control: no-store");
if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
  http_response_code(204);
  exit;
}

function morse_slug($value) {
  $slug = strtolower(trim($value));
  if (!preg_match("/^[a-z0-9][a-z0-9-]{1,22}[a-z0-9]$/", $slug)) return "";
  return $slug;
}

function morse_file($slug) {
  return rtrim(sys_get_temp_dir(), "\\/") . DIRECTORY_SEPARATOR . "morse-" . $slug . ".json";
}

// Big sites are published in pieces: every page is split into parts of up to 1000 blocks,
// each part is a JSON file named by its SHA-256, and a small manifest lists them.
// The viewer loads the manifest, then only the parts of the page it shows.
// Parts that did not change are not sent again.
function morse_parts_dir($slug) {
  return rtrim(sys_get_temp_dir(), "\\/") . DIRECTORY_SEPARATOR . "morse-sites" . DIRECTORY_SEPARATOR . $slug;
}

function morse_hash($value) {
  $hash = strtolower((string) $value);
  return preg_match("/^[a-f0-9]{64}$/", $hash) ? $hash : "";
}

function morse_clear_parts($slug, $keep) {
  $dir = morse_parts_dir($slug);
  if (!is_dir($dir)) return;
  foreach (scandir($dir) as $name) {
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    if (!is_file($path)) continue;
    if (preg_match("/^([a-f0-9]{64})\\.json$/", $name, $m) && isset($keep[$m[1]])) continue;
    if (substr($name, -5) === ".part" && filemtime($path) > time() - 3600) continue;
    @unlink($path);
  }
}

if ($_SERVER["REQUEST_METHOD"] === "GET" && isset($_GET["part"])) {
  $slug = morse_slug(isset($_GET["site"]) ? $_GET["site"] : "");
  $hash = morse_hash($_GET["part"]);
  $file = $slug && $hash ? morse_parts_dir($slug) . DIRECTORY_SEPARATOR . $hash . ".json" : "";
  if ($file === "" || !is_file($file)) {
    http_response_code(404);
    echo json_encode(["error" => "missing"]);
    exit;
  }
  header("Cache-Control: public, max-age=31536000, immutable");
  readfile($file);
  exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_GET["part"])) {
  $slug = morse_slug(isset($_GET["slug"]) ? $_GET["slug"] : "");
  $hash = morse_hash($_GET["part"]);
  $i = isset($_GET["i"]) ? (int) $_GET["i"] : -1;
  $n = isset($_GET["n"]) ? (int) $_GET["n"] : 0;
  $raw = file_get_contents("php://input");
  if ($slug === "" || $hash === "" || $n < 1 || $n > 64 || $i < 0 || $i >= $n || $raw === false || strlen($raw) > 4000000) {
    http_response_code(400);
    echo json_encode(["error" => "bad part"]);
    exit;
  }
  $dir = morse_parts_dir($slug);
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  $final = $dir . DIRECTORY_SEPARATOR . $hash . ".json";
  if (is_file($final)) {
    echo json_encode(["ok" => true, "done" => true]);
    exit;
  }
  if (@file_put_contents($dir . DIRECTORY_SEPARATOR . $hash . "." . $i . ".part", $raw) === false) {
    http_response_code(500);
    echo json_encode(["error" => "save"]);
    exit;
  }
  for ($k = 0; $k < $n; $k++) {
    if (!is_file($dir . DIRECTORY_SEPARATOR . $hash . "." . $k . ".part")) {
      echo json_encode(["ok" => true, "done" => false]);
      exit;
    }
  }
  $all = "";
  for ($k = 0; $k < $n; $k++) $all .= file_get_contents($dir . DIRECTORY_SEPARATOR . $hash . "." . $k . ".part");
  for ($k = 0; $k < $n; $k++) @unlink($dir . DIRECTORY_SEPARATOR . $hash . "." . $k . ".part");
  if (hash("sha256", $all) !== $hash) {
    http_response_code(400);
    echo json_encode(["error" => "hash"]);
    exit;
  }
  if (@file_put_contents($final, $all) === false) {
    http_response_code(500);
    echo json_encode(["error" => "save"]);
    exit;
  }
  echo json_encode(["ok" => true, "done" => true]);
  exit;
}

if ($_SERVER["REQUEST_METHOD"] === "GET") {
  $slug = morse_slug(isset($_GET["site"]) ? $_GET["site"] : "");
  $file = $slug ? morse_file($slug) : "";
  if ($file === "" || !is_file($file)) {
    http_response_code(404);
    echo json_encode(["error" => "missing"]);
    exit;
  }
  readfile($file);
  exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
  http_response_code(405);
  echo json_encode(["error" => "post"]);
  exit;
}
$raw = file_get_contents("php://input");
if ($raw === false || strlen($raw) > 99000000) {
  http_response_code(413);
  echo json_encode(["error" => "too big"]);
  exit;
}
$data = json_decode($raw, true);
if (!is_array($data)) {
  http_response_code(400);
  echo json_encode(["error" => "bad json"]);
  exit;
}
$slug = morse_slug(isset($data["slug"]) ? $data["slug"] : "");
if ($slug === "") {
  http_response_code(400);
  echo json_encode(["error" => "bad name"]);
  exit;
}
if (isset($data["check"]) && is_array($data["check"])) {
  $have = [];
  foreach ($data["check"] as $value) {
    $hash = morse_hash($value);
    if ($hash && is_file(morse_parts_dir($slug) . DIRECTORY_SEPARATOR . $hash . ".json")) $have[] = $hash;
  }
  echo json_encode(["have" => $have]);
  exit;
}
if (isset($data["manifest"])) {
  $hash = morse_hash($data["manifest"]);
  $dir = morse_parts_dir($slug);
  $file = $hash ? $dir . DIRECTORY_SEPARATOR . $hash . ".json" : "";
  $manifest = $file !== "" && is_file($file) ? file_get_contents($file) : false;
  if ($manifest === false) {
    http_response_code(409);
    echo json_encode(["error" => "missing parts"]);
    exit;
  }
  $keep = [$hash => true];
  preg_match_all('/"parts":\[("[a-f0-9]{64}"(?:,"[a-f0-9]{64}")*)\]/', $manifest, $lists);
  foreach ($lists[1] as $list) {
    foreach (explode(",", $list) as $value) {
      $part = trim($value, '"');
      if (!is_file($dir . DIRECTORY_SEPARATOR . $part . ".json")) {
        http_response_code(409);
        echo json_encode(["error" => "missing parts"]);
        exit;
      }
      $keep[$part] = true;
    }
  }
  if (@file_put_contents(morse_file($slug), $manifest) === false) {
    http_response_code(500);
    echo json_encode(["error" => "save"]);
    exit;
  }
  morse_clear_parts($slug, $keep);
  echo json_encode(["ok" => true, "slug" => $slug]);
  exit;
}
$site = $data["site"] ?? null;
if (!is_array($site) || !isset($site["pages"]) || !is_array($site["pages"])) {
  http_response_code(400);
  echo json_encode(["error" => "bad site"]);
  exit;
}
$payload = json_encode(
  [
    "title" => isset($site["title"]) ? $site["title"] : $slug,
    "pages" => $site["pages"],
    "width" => isset($site["width"]) ? (int) $site["width"] : 0,
  ],
  JSON_UNESCAPED_SLASHES
);
if ($payload === false) {
  http_response_code(400);
  echo json_encode(["error" => "encode"]);
  exit;
}
if (@file_put_contents(morse_file($slug), $payload) === false) {
  http_response_code(500);
  echo json_encode(["error" => "save"]);
  exit;
}
morse_clear_parts($slug, []);
echo json_encode(["ok" => true, "slug" => $slug]);
