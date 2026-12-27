<?php
/**
 * Shared master server query helpers.
 *
 * Queries the local Quetoo master server (UDP port 1996) for the list of
 * registered public dedicated servers.  Exposes is_registered_server() and
 * server_hostname() for use by API endpoints.
 *
 * The server list is cached in /tmp to avoid hammering the master on every
 * inbound request.
 */

define('MASTER_HOST',  'giblets.quetoo.org');
define('MASTER_PORT',  1996);
define('MASTER_QUERY', "\xFF\xFF\xFF\xFFgetservers "); // and the product
define('MASTER_REPLY', "\xFF\xFF\xFF\xFFservers ");
define('CACHE_FILE',   '/tmp/quetoo_servers.json');
define('CACHE_TTL',    60);   // seconds — master list

define('INFO_CACHE_FILE', '/tmp/quetoo_server_info.json');
define('INFO_CACHE_TTL',  300); // seconds — per-server info strings

/**
 * @brief Query the master server for each product's servers and return an array of ['ip', 'port'] pairs.
 *
 * The master lists only the servers of the product that a query names. One from before products were named
 * answers either query with every server, so that a server may be listed twice, and is kept once.
 */
function query_master_servers(): array {
  $servers = [];
  foreach (PRODUCTS as $product) {
    foreach (query_master_product($product) as $s) {
      $servers["{$s['ip']}:{$s['port']}"] = $s;
    }
  }
  return array_values($servers);
}

/**
 * @brief Query the master server for one product's servers.
 */
function query_master_product(string $product): array {
  $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
  if ($sock === false) {
    error_log('quetoo-stats: socket_create failed: ' . socket_strerror(socket_last_error()));
    return [];
  }

  socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 2, 'usec' => 0]);

  $query = MASTER_QUERY . $product;
  if (@socket_sendto($sock, $query, strlen($query), 0, MASTER_HOST, MASTER_PORT) === false) {
    error_log('quetoo-stats: socket_sendto failed: ' . socket_strerror(socket_last_error($sock)));
    socket_close($sock);
    return [];
  }

  $response = '';
  @socket_recvfrom($sock, $response, 65535, 0, $addr, $port);
  socket_close($sock);

  $header     = MASTER_REPLY;
  $header_len = strlen($header);

  if (strlen($response) < $header_len || strncmp($response, $header, $header_len) !== 0) {
    error_log('quetoo-stats: unexpected master server response');
    return [];
  }

  $servers = [];
  $offset  = $header_len;

  while ($offset + 6 <= strlen($response)) {
    $parts     = unpack('C4ip/nport', substr($response, $offset, 6));
    $servers[] = [
      'ip'   => "{$parts['ip1']}.{$parts['ip2']}.{$parts['ip3']}.{$parts['ip4']}",
      'port' => (int) $parts['port'],
    ];
    $offset += 6;
  }

  return $servers;
}

/**
 * @brief Return the cached server list, refreshing from the master if stale.
 */
function get_registered_servers(): array {
  if (file_exists(CACHE_FILE) && (time() - filemtime(CACHE_FILE)) < CACHE_TTL) {
    $cached = json_decode(file_get_contents(CACHE_FILE), true);
    if (is_array($cached)) {
      return $cached;
    }
  }

  $servers = query_master_servers();
  file_put_contents(CACHE_FILE, json_encode($servers), LOCK_EX);
  return $servers;
}

/**
 * @brief Returns true if $ip is a registered public dedicated server.
 */
function is_registered_server(string $ip): bool {
  foreach (get_registered_servers() as $s) {
    if ($s['ip'] === $ip) {
      return true;
    }
  }
  return false;
}

/**
 * @brief Query a single game server for its info string.
 *        Sends the Quetoo "status" OOB packet and parses the response.
 *        Returns the sv_hostname string, or null on failure.
 */
function query_server_info(string $ip, int $port): ?string {
  $sock = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
  if ($sock === false) {
    return null;
  }

  socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ['sec' => 2, 'usec' => 0]);

  $query = "\xFF\xFF\xFF\xFFstatus\n";
  if (@socket_sendto($sock, $query, strlen($query), 0, $ip, $port) === false) {
    socket_close($sock);
    return null;
  }

  $response = '';
  @socket_recvfrom($sock, $response, 65535, 0, $addr, $rport);
  socket_close($sock);

  $prefix = "\xFF\xFF\xFF\xFFstatus\n";
  if (strncmp($response, $prefix, strlen($prefix)) !== 0) {
    return null;
  }

  $body       = substr($response, strlen($prefix));
  $newline    = strpos($body, "\n");
  if ($newline === false) {
    return null;
  }

  $parts = explode('\\', substr($body, 0, $newline));
  if (isset($parts[0]) && $parts[0] === '') {
    array_shift($parts);
  }

  for ($i = 0; $i + 1 < count($parts); $i += 2) {
    if ($parts[$i] === 'sv_hostname') {
      $hostname = trim($parts[$i + 1]);
      return $hostname !== '' ? $hostname : null;
    }
  }

  return null;
}

/**
 * @brief Return the cached map of IP -> sv_hostname, refreshing if stale.
 *
 * Stored rows only ever record a server's IP, never its port, so if multiple
 * registered server instances share an IP on different ports (e.g. separate
 * DM/CTF instances on one host), there is no way to know which instance a
 * given historical row actually came from. Rather than guessing (e.g. by
 * silently keeping whichever instance was queried last), such IPs are left
 * out of the map entirely, so callers fall back to treating them as
 * unresolved.
 */
function get_server_info_map(): array {
  if (file_exists(INFO_CACHE_FILE) && (time() - filemtime(INFO_CACHE_FILE)) < INFO_CACHE_TTL) {
    $cached = json_decode(file_get_contents(INFO_CACHE_FILE), true);
    if (is_array($cached)) {
      return $cached;
    }
  }

  $map = [];
  $counts = [];
  foreach (get_registered_servers() as $s) {
    $hostname = query_server_info($s['ip'], $s['port']);
    if ($hostname === null) {
      continue;
    }

    $counts[$s['ip']] = ($counts[$s['ip']] ?? 0) + 1;
    if ($counts[$s['ip']] === 1) {
      $map[$s['ip']] = $hostname;
    } else {
      // Ambiguous: multiple instances share this IP. Leave it unresolved.
      unset($map[$s['ip']]);
    }
  }

  file_put_contents(INFO_CACHE_FILE, json_encode($map), LOCK_EX);
  return $map;
}

/**
 * @brief Reads the `X-Quetoo-Port` header sent by newer Quetoo dedicated
 * servers, identifying which instance (of potentially several sharing a
 * single public IP) reported this request. Returns null if absent/invalid.
 */
function reported_port(): ?int {
  $value = $_SERVER['HTTP_X_QUETOO_PORT'] ?? null;
  if ($value === null || !ctype_digit((string) $value)) {
    return null;
  }
  $port = (int) $value;
  return ($port > 0 && $port <= 65535) ? $port : null;
}

/**
 * @brief Reads the `X-Quetoo-Hostname` header sent by newer Quetoo dedicated
 * servers, i.e. the reporting server's own `sv_hostname` cvar value at the
 * time of the request. Returns null if absent/empty.
 */
function reported_hostname(): ?string {
  $value = trim((string) ($_SERVER['HTTP_X_QUETOO_HOSTNAME'] ?? ''));
  return $value !== '' ? substr($value, 0, 255) : null;
}

/**
 * @brief The product of a server too old to name one, and of a request that asks for none.
 */
define('DEFAULT_PRODUCT', 'quetoo');

/**
 * @brief The products whose servers may post their matches, and are listed.
 */
define('PRODUCTS', [DEFAULT_PRODUCT, 'aces']);

/**
 * @brief Returns a product's name as it is stored and compared: lowercase letters, digits, hyphens and
 * underscores, 32 at most. Anything else is the default product's.
 */
function product_name(?string $value): string {
  $value = strtolower(trim((string) $value));
  return preg_match('/^[a-z0-9_-]{1,32}$/', $value) ? $value : DEFAULT_PRODUCT;
}

/**
 * @brief Reads the `X-Quetoo-Product` header, by which a dedicated server names the product that its game
 * module belongs to, e.g. "quetoo" or "aces".
 */
function reported_product(): string {
  return product_name($_SERVER['HTTP_X_QUETOO_PRODUCT'] ?? null);
}

/**
 * @brief Returns the display hostname for a server IP.
 *
 * Priority: SERVER_HOSTNAMES config override > self-reported X-Quetoo-Hostname
 * header (authoritative — the server knows its own hostname/port, so this is
 * unambiguous even when multiple instances share one IP) > live status query
 * (best-effort fallback for older clients that don't send the header; skipped
 * entirely for IPs with multiple registered instances, since it cannot tell
 * them apart) > IP fallback.
 */
function server_hostname(string $ip, ?string $reported_hostname = null): string {
  $overrides = defined('SERVER_HOSTNAMES') ? SERVER_HOSTNAMES : [];
  if (isset($overrides[$ip])) {
    return $overrides[$ip];
  }

  if ($reported_hostname !== null) {
    return $reported_hostname;
  }

  $map = get_server_info_map();
  return $map[$ip] ?? $ip;
}

/**
 * @brief Rewrites camelCase keys in a posted event to the snake_case names the
 * columns use.
 *
 * Quetoo v1.0.106 through v1.0.108 took the JSON key from the C struct member
 * name, so renaming `GameFrag::attacker_guid` to `attackerGuid` renamed the
 * key with it. Builds on either side of that window state the key explicitly
 * and post snake_case, so this rewrite covers those three releases alone. It
 * MUST stay until no server in the field runs one of them.
 */
function normalize_event_keys(array $event): array {
  $normalized = [];
  foreach ($event as $key => $value) {
    $normalized[strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $key))] = $value;
  }
  return $normalized;
}
