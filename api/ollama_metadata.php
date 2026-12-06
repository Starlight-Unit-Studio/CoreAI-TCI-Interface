<?php
declare(strict_types=1);
require_once __DIR__ . '/model_catalog.php';

/** Ollama URL next to the operator's chat URL, e.g. /api/show or /api/ps. */
function coreui_ollama_api_url(string $endpoint): string {
  $tags = coreui_ollama_tags_url();
  return (string)preg_replace('~/api/tags$~', '/api/' . $endpoint, $tags);
}

function coreui_ollama_read_json(string $endpoint, ?array $post = null): ?array {
  if (!function_exists('curl_init')) return null;
  try {
    $ch = curl_init(coreui_ollama_api_url($endpoint));
  } catch (Throwable $e) {
    return null;
  }
  if (!$ch) return null;
  $opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 2,
    CURLOPT_TIMEOUT => 5,
    CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
    CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
  ];
  if ($post !== null) {
    $opts[CURLOPT_POST] = true;
    $opts[CURLOPT_POSTFIELDS] = json_encode($post, JSON_UNESCAPED_SLASHES);
  }
  curl_setopt_array($ch, $opts);
  $raw = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  if (!is_string($raw) || $status < 200 || $status >= 300) return null;
  $json = json_decode($raw, true);
  return is_array($json) ? $json : null;
}

/** Model name as /api/ps reports it: lower case, ":latest" when no tag is given. */
function coreui_ollama_model_key(string $name): string {
  $name = strtolower(trim($name));
  return ($name !== '' && !str_contains($name, ':')) ? $name . ':latest' : $name;
}

