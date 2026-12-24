<?php
/**
 * GET /api/options
 *
 * Returns the distinct server hostnames and map names present in the frags
 * table, for use in populating filter dropdowns on the stats UI.
 *
 * Query parameters:
 *   product string  The product whose servers and maps to list (default "quetoo")
 *
 * Response:
 * {
 *   "servers": ["giblets.quetoo.org", ...],
 *   "levels":  ["dm_quetoo", ...]
 * }
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/common.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  http_response_code(405);
  echo json_encode(['error' => 'Method Not Allowed']);
  exit;
}

$pdo = db_connect();
$product = product_name($_GET['product'] ?? null);

$stmt = $pdo->prepare(
  "SELECT DISTINCT server_hostname FROM frags
   WHERE product = :product AND server_hostname IS NOT NULL AND server_hostname != ''
   ORDER BY server_hostname"
);
$stmt->execute([':product' => $product]);
$servers = $stmt->fetchAll(PDO::FETCH_COLUMN);

$stmt = $pdo->prepare(
  "SELECT DISTINCT level FROM frags
   WHERE product = :product
   ORDER BY level"
);
$stmt->execute([':product' => $product]);
$levels = $stmt->fetchAll(PDO::FETCH_COLUMN);

echo json_encode(['servers' => array_values($servers), 'levels' => array_values($levels)]);
