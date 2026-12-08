<?php
declare(strict_types=1);

/** Classify bounded local Ollama diagnostics. Never persist provider text or paths. */
function coreui_ollama_error_code(string $message): string {
  $text = strtolower(substr($message, 0, 16384));
  if (trim($text) === '') return '';
  if (preg_match('~requires more (?:system )?memory|not enough (?:system )?memory|out of memory|failed to allocate|cannot allocate memory~', $text)) {
    return 'ollama_memory';
  }
  if (preg_match('~(?:unknown|unsupported) (?:model )?architecture|architecture[^\n]{0,80}(?:not supported|unsupported)~', $text)) {
    return 'ollama_architecture';
  }
  if (preg_match('~does not support thinking|thinking[^\n]{0,60}not supported~', $text)) return 'ollama_thinking';
  if (preg_match('~(?:missing|not found)[^\n]{0,60}tensor|tensor[^\n]{0,80}(?:not found|missing)~', $text)) return 'ollama_tensor';
  if (preg_match('~(?:model )?runner[^\n]{0,100}(?:stopped|terminated|crashed|exit status)|llama-server[^\n]{0,80}terminated~', $text)) return 'ollama_runner';
  if (preg_match('~(?:unable|failed) to load (?:model|clip)|model failed to load~', $text)) return 'ollama_load';
  if (preg_match('~model[^\n]{0,180}(?:not found|does not exist)~', $text)) return 'ollama_missing';
  return 'ollama_error';
}

/** A pretty-printed HTTP error is not NDJSON. Read its envelope, never its raw body as a message. */
function coreui_ollama_error_body_code(string $body): string {
  $json = json_decode(substr($body, 0, 16384), true);
  return is_array($json) && is_string($json['error'] ?? null)
    ? coreui_ollama_error_code($json['error']) : '';
}

/** Only the installed runtime's bounded version identifier may enter diagnostics. */
function coreui_ollama_error_version_value(mixed $value): string {
  return is_string($value) && strlen($value) <= 80
    && preg_match('~^[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9.-]{1,60})?$~D', $value) === 1 ? $value : '';
}

function coreui_ollama_error_version(): string {
  static $version = null;
  if ($version !== null) return $version;
  require_once __DIR__ . '/ollama_metadata.php';
  $meta = coreui_ollama_read_json('version');
  return $version = coreui_ollama_error_version_value($meta['version'] ?? null);
}

/** Fixed operator guidance; caller-controlled error text is never shown to chat readers. */
function coreui_ollama_error_hint(string $code): string {
  return match ($code) {
    'ollama_memory' => 'Ollama meldet zu wenig Arbeitsspeicher zum Laden des Cores.',
    'ollama_architecture' => 'Ollama kann die Architektur dieser Datei nicht ausführen. Bitte Laufzeitversion und gewählte Core-Datei prüfen.',
    'ollama_thinking' => 'Ollama meldet, dass dieser Core den angeforderten Denkmodus nicht unterstützt.',
    'ollama_tensor' => 'Ollama meldet fehlende Modellbestandteile. Bitte die gewählte Core-Datei und ihre Kompatibilität prüfen.',
    'ollama_runner' => 'Der ausführende Ollama-Prozess wurde beendet. Die Serverprotokolle enthalten weitere Einzelheiten.',
    'ollama_load' => 'Ollama konnte den Core nicht laden. Bitte die Core-Datei und die Serverprotokolle prüfen.',
    'ollama_missing' => 'Ollama findet den ausgewählten Core nicht mehr.',
    default => '',
  };
}
