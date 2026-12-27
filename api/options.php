<?php
/**
 * GET /api/options
 *
 * Returns the distinct server hostnames and map names present in the frags
 * and results tables, for use in populating filter dropdowns on the stats UI.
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
  "SELECT DISTINCT server_hostname FROM (
     SELECT server_hostname FROM frags WHERE product = :product
     UNION
     SELECT server_hostname FROM results WHERE product = :r_product
   ) hostnames
   WHERE server_hostname IS NOT NULL AND server_hostname != ''
   ORDER BY server_hostname"
);
$stmt->execute([':product' => $product, ':r_product' => $product]);
$servers = $stmt->fetchAll(PDO::FETCH_COLUMN);

$stmt = $pdo->prepare(
  "SELECT level FROM frags WHERE product = :product
   UNION
   SELECT level FROM results WHERE product = :r_product
   ORDER BY level"
);
$stmt->execute([':product' => $product, ':r_product' => $product]);
$levels = $stmt->fetchAll(PDO::FETCH_COLUMN);

echo json_encode(['servers' => array_values($servers), 'levels' => array_values($levels)]);
