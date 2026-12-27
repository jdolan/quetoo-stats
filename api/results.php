<?php
/**
 * POST /api/results
 *
 * Accepts a JSON array of the results of a match from a Quetoo dedicated
 * server, one for each human player, and inserts them into the results table.
 * Raw GUIDs are hashed with a server-side HMAC-SHA256 salt before storage.
 *
 * Expected payload:
 * [
 *   {
 *     "level":       "cappy",
 *     "player":      "PlayerA",
 *     "player_guid": "xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx",
 *     "team":        "Entente",
 *     "points":      27,
 *     "objectives":  4,
 *     "frags":       3,
 *     "assists":     2,
 *     "deaths":      1,
 *     "duration":    1140,
 *     "time":        1716000000
 *   },
 *   ...
 * ]
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/common.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['error' => 'Method Not Allowed']);
  exit;
}

if (!is_registered_server($_SERVER['REMOTE_ADDR'])) {
  http_response_code(403);
  echo json_encode(['error' => 'Forbidden']);
  exit;
}

$body    = file_get_contents('php://input');
$results = json_decode($body, true);

if (!is_array($results) || empty($results)) {
  http_response_code(400);
  echo json_encode(['error' => 'Expected a non-empty JSON array']);
  exit;
}

$pdo = db_connect();

// Generate a UUID v4 for this batch — all results from one POST share a match_id.
$match_id = uuid4();

$stmt = $pdo->prepare(
  'INSERT INTO results (match_id, server_ip, server_port, server_hostname, product, level, player, player_guid, team, points, objectives, frags, assists, deaths, duration, `time`)
   VALUES (:match_id, :server_ip, :server_port, :server_hostname, :product, :level, :player, :player_guid, :team, :points, :objectives, :frags, :assists, :deaths, :duration, :time)'
);

$pdo->beginTransaction();

$server_ip = $_SERVER['REMOTE_ADDR'] ?? null;
$server_port = reported_port();
$server_hostname = server_hostname($server_ip, reported_hostname());
$product = reported_product();
$inserted = 0;

try {
  foreach ($results as $r) {
    if (!isset($r['level'], $r['player'], $r['player_guid'])) {
      continue;
    }

    $stmt->execute([
      ':match_id'        => $match_id,
      ':server_ip'       => $server_ip,
      ':server_port'     => $server_port,
      ':server_hostname' => $server_hostname,
      ':product'         => $product,
      ':level'           => substr($r['level'],  0, 64),
      ':player'          => substr($r['player'], 0, 64),
      ':player_guid'     => hash_guid($r['player_guid']),
      ':team'            => isset($r['team']) ? substr($r['team'], 0, 64) : null,
      ':points'          => (int) ($r['points'] ?? 0),
      ':objectives'      => (int) ($r['objectives'] ?? 0),
      ':frags'           => (int) ($r['frags'] ?? 0),
      ':assists'         => (int) ($r['assists'] ?? 0),
      ':deaths'          => (int) ($r['deaths'] ?? 0),
      ':duration'        => max(0, (int) ($r['duration'] ?? 0)),
      ':time'            => isset($r['time']) ? (int) $r['time'] : null,
    ]);
    $inserted++;
  }

  $pdo->commit();
} catch (Exception $e) {
  $pdo->rollBack();
  http_response_code(500);
  echo json_encode(['error' => 'Internal error']);
  exit;
}

echo json_encode(['inserted' => $inserted, 'match_id' => $match_id]);
