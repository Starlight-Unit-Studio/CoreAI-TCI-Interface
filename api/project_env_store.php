<?php
declare(strict_types=1);
/**
 * CoreAI 0.8.45 (issue #274): the lasting work environment of a workspace, as the tab Dateien and Mara
 * see it. The worker (tools/ember_project_env.py) owns the container; this file reads its row, the
 * account's mode and the configured times, and asks the worker to reset it.
 */

const COREUI_PENV_STATES = ['active', 'paused'];

function coreui_penv_ready(PDO $pdo): bool {
  static $memo = [];
  $key = spl_object_id($pdo);
  if (!array_key_exists($key, $memo)) {
    try {
      $pdo->query('SELECT project_id, mode, state, reset_requested_at FROM stu_console_project_envs LIMIT 0');
      $memo[$key] = true;
    } catch (Throwable $e) {
      $memo[$key] = false;
    }
  }
  return $memo[$key];
}

/** On and set up (migration 059): commands and processes use the lasting environment, also without saved files. */
function coreui_penv_enabled(PDO $pdo): bool {
  return coreui_penv_settings()['enabled'] && coreui_penv_ready($pdo);
}

/** The configured times and limits (same defaults as the worker). */
function coreui_penv_settings(): array {
  $num = static function (string $name, float $default, float $low, float $high): float {
    $value = defined($name) ? (float)constant($name) : $default;
    return max($low, min($high, $value));
  };
  $enabled = !defined('STU_EMBER_ENV_ENABLED') || !in_array(strtolower(trim((string)STU_EMBER_ENV_ENABLED)), ['0', 'false', 'no', 'off', ''], true);
  return [
    'enabled' => $enabled,
    'pause_minutes' => (int)$num('STU_EMBER_ENV_PAUSE_MINUTES', 30, 1, 1440),
    'delete_days' => (int)$num('STU_EMBER_ENV_DELETE_DAYS', 7, 0, 365),
    'max_mb' => (int)$num('STU_EMBER_ENV_MAX_MB', 8192, 256, 1048576),
  ];
}

/** root for Inhaber and Admin, user for everyone else and for guests (pure, as the worker decides). */
function coreui_penv_mode_for(int $level, bool $guest): string {
  return !$guest && in_array($level, [0, 1], true) ? 'root' : 'user';
}

function coreui_penv_account_mode(PDO $pdo, int $uid): string {
  $st = $pdo->prepare('SELECT permission_level, is_guest FROM stu_users WHERE id = ? LIMIT 1');
  $st->execute([$uid]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  return is_array($row) ? coreui_penv_mode_for((int)$row['permission_level'], (int)$row['is_guest'] === 1) : 'user';
}

/**
 * What the workspace's environment looks like (the project must belong to the account): state none,
 * active, paused or resetting; the mode it has (or would get); its size; when it pauses or is removed.
 */
function coreui_penv_status(PDO $pdo, int $uid, string $projectId): array {
  coreui_pfiles_require($pdo, $uid, $projectId);
  $settings = coreui_penv_settings();
  $out = ['enabled' => $settings['enabled'] && coreui_penv_ready($pdo), 'state' => 'none',
    'mode' => coreui_penv_account_mode($pdo, $uid), 'size_bytes' => 0, 'last_used_at' => null, 'delete_at' => null,
    'pause_minutes' => $settings['pause_minutes'], 'delete_days' => $settings['delete_days'], 'max_mb' => $settings['max_mb']];
  if (!$out['enabled']) return $out;
  $st = $pdo->prepare('SELECT mode, state, size_bytes, last_used_at, reset_requested_at
    FROM stu_console_project_envs WHERE project_id = ? AND user_id = ? LIMIT 1');
  $st->execute([$projectId, $uid]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!is_array($row)) return $out;
  // A role change counts as a reset (the worker does it before the next command): the new mode is shown.
  $changed = (string)$row['mode'] !== $out['mode'];
  $out['state'] = $row['reset_requested_at'] !== null || $changed ? 'resetting'
    : (in_array((string)$row['state'], COREUI_PENV_STATES, true) ? (string)$row['state'] : 'none');
  $out['size_bytes'] = (int)$row['size_bytes'];
  $out['last_used_at'] = $row['last_used_at'];
  $out['delete_at'] = coreui_penv_delete_at($row['last_used_at'], $settings['delete_days']);
  return $out;
}

/** The day an unused environment is removed (same clock as last_used_at), or null when it never is. */
function coreui_penv_delete_at($lastUsed, int $days): ?string {
  if ($days <= 0 || !is_string($lastUsed)) return null;
  $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($lastUsed, 0, 19), new DateTimeZone('UTC'));
  return $at instanceof DateTimeImmutable ? $at->modify('+' . $days . ' days')->format('Y-m-d H:i:s') : null;
}

/** Ask the worker to remove the environment; the next command starts a fresh one. */
function coreui_penv_reset(PDO $pdo, int $uid, string $projectId): array {
  coreui_pfiles_require($pdo, $uid, $projectId);
  if (coreui_penv_ready($pdo)) {
    $pdo->prepare('UPDATE stu_console_project_envs SET reset_requested_at = NOW()
      WHERE project_id = ? AND user_id = ? AND reset_requested_at IS NULL')->execute([$projectId, $uid]);
  }
  return coreui_penv_status($pdo, $uid, $projectId);
}

/** What Mara knows about the environment, for her project prompt ('' when it is off). */
function coreui_penv_hint(array $status, bool $compact): string {
  if (empty($status['enabled'])) return '';
  $root = ($status['mode'] ?? 'user') === 'root';
  $times = 'Nach ' . (int)$status['pause_minutes'] . ' Minuten ohne Nutzung pausiert sie (alles bleibt erhalten, laufende Dienste enden)'
    . ((int)$status['delete_days'] > 0 ? ', nach ' . (int)$status['delete_days'] . ' Tagen ohne Nutzung wird sie geloescht.' : '.');
  if ($compact) {
    return ' Die Umgebung bleibt bestehen: Installiertes (npm, pip, .venv' . ($root ? ', apt als root' : '') . ') bleibt fuer spaetere Befehle;'
      . ' Befehle und Prozesse teilen localhost. ' . $times
      . ' [PY] laeuft getrennt in einer frischen Sandbox; was hier installiert ist oder laeuft, pruefst du mit [AUSFUEHREN: befehl].';
  }
  $text = "DAUERHAFTE UMGEBUNG: Dieser Arbeitsbereich hat eine eigene Umgebung, die zwischen Befehlen bestehen bleibt, wie ein "
    . "Entwicklungsrechner. Was Befehle in /work anlegen (node_modules, .venv, Build-Ordner, eine SQLite-Datei) und was im "
    . "Home-Verzeichnis landet (npm-Cache, pip install --user, npm install -g), bleibt fuer spaetere Befehle und Prozesse erhalten; "
    . "installiere also nicht vor jedem Test neu. Gespeicherte Projektdateien werden vor jedem Befehl hineinkopiert und haben "
    . "Vorrang; was ein Befehl erzeugt, ist nicht im Projekt gespeichert (das tust du mit den Dateiwerkzeugen). Befehle und "
    . "Prozesse teilen sich localhost: ein Test erreicht einen laufenden Server unter http://127.0.0.1:PORT. ";
  $text .= $root
    ? "Du arbeitest dort als root: Systempakete installierst du mit [AUSFUEHREN: apt-get update && apt-get install -y paket] "
      . "(zum Beispiel mariadb-server, postgresql, redis-server), sie bleiben installiert. Einen Dienst startest du im Hintergrund, "
      . "zum Beispiel [AUSFUEHREN: service mariadb start]; er laeuft, bis die Umgebung pausiert, danach startest du ihn neu. "
    : "Du arbeitest dort als einfacher Nutzer, das System ist schreibgeschuetzt: Systempakete (apt) gehen hier nicht; "
      . "npm, pip und Python-venv funktionieren, als Datenbank nimm SQLite. ";
  // 0.8.47: "Pruef es mit mariadb --version" was answered with [PY] (a fresh sandbox that never saw this
  // environment) or with an announcement and no marker at all.
  return $text . $times . ' [PY] laeuft getrennt davon in einer frischen Sandbox ohne diese Umgebung: ob hier etwas '
    . 'installiert ist oder laeuft, pruefst du nur mit [AUSFUEHREN: befehl], zum Beispiel [AUSFUEHREN: mariadb --version]. '
    . "Kuendige einen Befehl nicht nur an: setze den Marker, das Ergebnis kommt von der Umgebung.\n";
}
