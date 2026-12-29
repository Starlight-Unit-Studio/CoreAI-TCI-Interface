<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.58: the optional client certificate check of the team bridge's MCP access.
 *
 * Some hosted MCP clients present a client certificate of their provider on every TLS connection, in
 * addition to OAuth. The Inhaber can ask for it per application on the list of allowed applications
 * (Admin Core): the name the certificate must carry (a DNS name of its subjectAltName) and the CA
 * certificates it must chain to (pasted as PEM, from the provider's documentation). Nothing provider
 * specific is written in CoreAI's code. An application without this rule is never asked for a
 * certificate, so other TCIs are not shut out.
 *
 * TLS ends at the operator's outer reverse proxy, not in CoreAI. That proxy asks for a client
 * certificate without requiring one and always sets the request header X-CoreAI-Client-Cert to the
 * certificate of the TLS connection (or to nothing), overwriting whatever the client sent. CoreAI reads
 * the header only when the request comes from a trusted proxy (STU_TRUSTED_PROXIES), and checks the
 * certificate itself: valid now, made for client authentication, chained to the pasted CA certificates
 * and to nothing else (not to the system's CA list), and carrying the expected name. A leaf is not
 * pinned by its fingerprint, so a provider can renew it.
 */

require_once __DIR__ . '/abuse_guard.php'; // the trusted proxies and the address rules

const COREUI_TEAM_BRIDGE_CERT_HEADER = 'HTTP_X_COREAI_CLIENT_CERT';
const COREUI_TEAM_BRIDGE_CERT_CA_MAX = 4;
const COREUI_TEAM_BRIDGE_CERT_CA_BYTES = 16384;
const COREUI_TEAM_BRIDGE_CERT_HEADER_BYTES = 16384;

/** The base64 bodies of the PEM certificates in $text, or null when $text holds anything else. */
function coreui_team_bridge_cert_pem_blocks(string $text): ?array {
  $count = preg_match_all('/-----BEGIN CERTIFICATE-----([A-Za-z0-9+\/=\s]+)-----END CERTIFICATE-----/', $text, $m);
  if ($count === false || $count === 0) return null;
  if (trim((string)preg_replace('/-----BEGIN CERTIFICATE-----[A-Za-z0-9+\/=\s]+-----END CERTIFICATE-----/', '', $text)) !== '') return null;
  return array_map(static fn(string $b64): string => (string)preg_replace('/\s+/', '', $b64), $m[1]);
}

/** One certificate from its base64 DER body, as PEM written by OpenSSL; null when it does not parse. */
function coreui_team_bridge_cert_pem(string $b64): ?string {
  $der = base64_decode($b64, true);
  if (!is_string($der) || $der === '') return null;
  $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
  $cert = @openssl_x509_read($pem);
  if ($cert === false || !openssl_x509_export($cert, $out)) return null;
  return $out;
}

/** A DNS name as a certificate carries it, in lowercase: at least two labels, no wildcard, no address. */
function coreui_team_bridge_cert_dns_name(mixed $value): ?string {
  if (!is_string($value) || $value === '' || strlen($value) > 253) return null;
  $name = strtolower($value);
  if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $name)) return null;
  return $name;
}

/**
 * The Inhaber's rule for one application: ['dns_name' => the name the certificate must carry,
 * 'ca' => 1 to 4 CA certificates as PEM]. Returned with the certificates as OpenSSL writes them; throws
 * invalid_settings for anything else (a certificate that is no CA, text around the PEM, more than 16 KiB).
 */
function coreui_team_bridge_cert_rule_normalise(mixed $in): array {
  if (!is_array($in) || array_is_list($in) || array_diff(array_keys($in), ['dns_name', 'ca']) !== [] || count($in) !== 2) {
    coreui_team_bridge_fail('invalid_settings', 422);
  }
  $name = coreui_team_bridge_cert_dns_name($in['dns_name'] ?? null);
  $ca = $in['ca'] ?? null;
  if ($name === null || !is_string($ca) || strlen($ca) > COREUI_TEAM_BRIDGE_CERT_CA_BYTES) coreui_team_bridge_fail('invalid_settings', 422);
  $blocks = coreui_team_bridge_cert_pem_blocks(str_replace("\r", '', $ca));
  if ($blocks === null || count($blocks) > COREUI_TEAM_BRIDGE_CERT_CA_MAX) coreui_team_bridge_fail('invalid_settings', 422);
  $out = [];
  foreach ($blocks as $b64) {
    $pem = coreui_team_bridge_cert_pem($b64);
    $info = $pem === null ? false : openssl_x509_parse($pem);
    $constraints = is_array($info) ? (string)($info['extensions']['basicConstraints'] ?? '') : '';
    if ($pem === null || !preg_match('/(^|,)\s*CA:TRUE\s*(,|$)/', $constraints) || in_array($pem, $out, true)) coreui_team_bridge_fail('invalid_settings', 422);
    $out[] = $pem;
  }
  return ['dns_name' => $name, 'ca' => implode('', $out)];
}

/**
 * The certificate the outer proxy put in the header, as PEM: URL-encoded PEM (nginx's
 * $ssl_client_escaped_cert), PEM with its line breaks turned into spaces or tabs, or base64 DER.
 * Exactly one certificate; null when the header is empty or holds anything else.
 */
function coreui_team_bridge_cert_from_header(string $header): ?string {
  $header = trim($header);
  if ($header === '' || strlen($header) > COREUI_TEAM_BRIDGE_CERT_HEADER_BYTES) return null;
  if (str_contains($header, '%')) $header = trim(rawurldecode($header));
  if (str_starts_with($header, '-----BEGIN CERTIFICATE-----')) {
    $blocks = coreui_team_bridge_cert_pem_blocks($header);
    return $blocks !== null && count($blocks) === 1 ? coreui_team_bridge_cert_pem($blocks[0]) : null;
  }
  return preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $header) === 1 ? coreui_team_bridge_cert_pem($header) : null;
}

/**
 * The header's certificate, read only when the request comes from a trusted proxy (pure, for the
 * self-test: $server is $_SERVER, $trusted the trusted networks). A client that sends the header itself
 * past the proxy is never believed.
 */
function coreui_team_bridge_cert_presented(array $server, array $trusted): ?string {
  $remote = coreui_ip_normalise((string)($server['REMOTE_ADDR'] ?? ''));
  if ($remote === '') return null;
  $fromProxy = false;
  foreach ($trusted as $cidr) {
    if (coreui_ip_in_cidr($remote, (string)$cidr)) { $fromProxy = true; break; }
  }
  if (!$fromProxy) return null;
  return coreui_team_bridge_cert_from_header((string)($server[COREUI_TEAM_BRIDGE_CERT_HEADER] ?? ''));
}

/**
 * Checks a presented certificate against an application's rule. Null when it passes, otherwise the
 * reason: client_cert_missing (none presented), client_cert_invalid (expired, not for client
 * authentication, or not chained to the rule's CA certificates), client_cert_name (the expected name
 * is not among its DNS names).
 */
function coreui_team_bridge_cert_check(?string $leaf, array $rule): ?string {
  if ($leaf === null) return 'client_cert_missing';
  $dir = sys_get_temp_dir() . '/coreai-ctb-' . bin2hex(random_bytes(8));
  $file = $dir . '/ca.pem';
  try {
    if (!@mkdir($dir, 0700)) return 'client_cert_invalid';
    if (@file_put_contents($file, (string)$rule['ca']) === false) return 'client_cert_invalid';
    @chmod($file, 0600);
    // The directory is passed as well, and it holds nothing but the file: with a file alone, OpenSSL adds
    // the system's CA directory to the trusted certificates, and any CA there would count.
    $ok = @openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_CLIENT, [$file, $dir]);
  } finally {
    if (is_file($file)) @unlink($file);
    if (is_dir($dir)) @rmdir($dir);
  }
  if ($ok !== true) return 'client_cert_invalid';
  $info = openssl_x509_parse($leaf);
  $names = [];
  foreach (explode(',', is_array($info) ? (string)($info['extensions']['subjectAltName'] ?? '') : '') as $entry) {
    $entry = trim($entry);
    if (str_starts_with($entry, 'DNS:')) $names[] = strtolower(substr($entry, 4));
  }
  return in_array((string)$rule['dns_name'], $names, true) ? null : 'client_cert_name';
}
