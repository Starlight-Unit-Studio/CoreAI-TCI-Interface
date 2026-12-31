<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ai_settings.php';
require_once __DIR__ . '/account_store.php';
require_once __DIR__ . '/guest_access.php';
require_once __DIR__ . '/guest_retention.php';
require_once __DIR__ . '/audit_retention.php';
require_once __DIR__ . '/account_orphans.php';
require_once __DIR__ . '/account_erasure_ledger.php';
require_once __DIR__ . '/profile_store.php';
require_once __DIR__ . '/model_access.php';
require_once __DIR__ . '/account_delete.php';
require_once __DIR__ . '/account_admin.php';
require_once __DIR__ . '/account_page_store.php';
require_once __DIR__ . '/tts_spike_store.php';
require_once __DIR__ . '/memory_origin.php';
require_once __DIR__ . '/image_spike_store.php';
require_once __DIR__ . '/image_gen.php';
require_once __DIR__ . '/image_ab_diagnostic.php';
require_once __DIR__ . '/core_generator_license.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/web_search_providers.php';
require_once __DIR__ . '/deep_research_settings.php';
require_once __DIR__ . '/browser_task_settings.php';
require_once __DIR__ . '/uninstall_store.php';
require_once __DIR__ . '/update_store.php';
require_once __DIR__ . '/files_store.php';
require_once __DIR__ . '/operations_store.php';
require_once __DIR__ . '/appearance_store.php';
require_once __DIR__ . '/legal_notice_store.php';
require_once __DIR__ . '/team_bridge_store.php';
require_once __DIR__ . '/team_bridge_oauth_store.php';
require_once __DIR__ . '/personal_tci_store.php';

/**
 * 0.9.67: the Cores of this server the owner can give the personal TCIs: installed in Ollama, chat Cores only
 * (never the image generator). Configured API Cores are independent of Ollama availability.
 */
function coreui_admin_tci_cores(PDO $pdo,int $uid): array {
  require_once __DIR__ . '/model_catalog.php';
  try {
    $models = coreui_ollama_models();
  } catch (Throwable) {
    $models=[];
  }
  $cores = [];
  foreach ($models as $model) {
    $name = (string)($model['name'] ?? '');
    if ($name === '' || coreui_core_is_generator($name) || coreui_provider_is_choice($name) || !coreui_tci_core_valid($name)) continue;
    $cores[] = ['name' => $name, 'label' => coreui_core_label($name),
      'cloud' => preg_match('~(?:^|[:._-])cloud(?:$|[:._-])~i', $name) === 1];
  }
  foreach (coreui_ai_external_cores($pdo,$uid) as $external) {
    $cores[]=['name'=>$external['name'],'label'=>$external['label'],'cloud'=>false,'external'=>true,
      'provider'=>$external['provider']];
  }
  return $cores;
}

$pdo = stu_pdo();
$actorId = stu_require_user_id();
$actorLevel = stu_require_permission_at_most(1, $pdo);
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = strtolower(trim((string)($_GET['action'] ?? 'overview')));

function coreui_admin_count(PDO $pdo, string $sql, array $params = []): int {
  try {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int)($st->fetchColumn() ?: 0);
  } catch (Throwable $e) {
    return 0;
  }
}

function coreui_admin_audit(PDO $pdo, int $actorId, string $action, string $type = '', string $targetId = '', array $detail = []): void {
  try {
    $st = $pdo->prepare(
      'INSERT INTO stu_admin_audit (actor_user_id, action_name, target_type, target_id, detail_json) VALUES (?, ?, ?, ?, ?)'
    );
    $json = $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    $st->execute([$actorId, $action, $type, $targetId, $json]);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) {
      stu__log_error(['type' => 'admin_audit_failed', 'action' => $action, 'message' => $e->getMessage()]);
    }
  }
}

/** Admin Core > Betrieb > E-Mail-Versand: what the page shows (0.6.82). */
function coreui_admin_mail_state(PDO $pdo, int $actorId): array {
  $st = $pdo->prepare('SELECT username FROM stu_users WHERE id = ? LIMIT 1');
  $st->execute([$actorId]);
  $address = (string)($st->fetchColumn() ?: '');
  return ['ok' => true, 'mail' => coreui_mail_public(coreui_mail_effective($pdo)),
    'test_address' => filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : '', 'csrf_token' => stu_csrf_token()];
}

function coreui_admin_log_path(): string {
  return dirname(__DIR__) . '/logs/stu_error.log';
}

/**
 * The last $limit lines of a log. 0.8.34: read backwards from the end in blocks; file() loaded the whole
 * never-rotated log into memory and the Logs view and "clear" died with a fatal error above ~280 MB.
 */
function coreui_admin_tail(string $file, int $limit, int $maxBytes = 4194304): array {
  if (!is_file($file) || !is_readable($file)) return [];
  $limit = max(1, min(2000, $limit));
  $fh = @fopen($file, 'rb');
  if ($fh === false) return [];
  $size = (int)(fstat($fh)['size'] ?? 0);
  $pos = $size;
  $buf = '';
  while ($pos > 0 && substr_count($buf, "\n") <= $limit && strlen($buf) < $maxBytes) {
    $read = (int)min(65536, $pos);
    $pos -= $read;
    fseek($fh, $pos);
    $buf = (string)fread($fh, $read) . $buf;
  }
  fclose($fh);
  $lines = explode("\n", rtrim($buf, "\n"));
  // Without the start of the file the first line may be cut in the middle.
  if ($pos > 0 && count($lines) > 1) array_shift($lines);
  if ($lines === ['']) return [];
  return array_slice($lines, -$limit);
}

function coreui_admin_setting_rows(PDO $pdo): array {
  $defaults = [
    'registration_enabled' => '0',
    'guest_enabled' => '0',
    'guest_retention_days' => '30',
    'guest_message_limit' => '5',
    'guest_network_guests' => '1',
    'guest_daily_messages' => '200',
    'guest_tool_web_enabled' => '1',
    'guest_tool_browse_enabled' => '1',
    'guest_tool_python_enabled' => '1',
    'guest_tool_image_enabled' => '1',
    'guest_image_daily_limit' => (string)COREUI_GUEST_IMAGES_DAILY_DEFAULT,
    'captcha_enabled' => '1',
    'maintenance_enabled' => '0',
    'maintenance_message' => '',
    'memory_default_enabled' => '1',
    'user_system_prompt_max_chars' => '6000',
    'tool_web_enabled' => defined('STU_EMBER_WEB_ENABLED') && STU_EMBER_WEB_ENABLED ? '1' : '0',
    'tool_browse_enabled' => defined('STU_EMBER_BROWSE_ENABLED') && STU_EMBER_BROWSE_ENABLED ? '1' : '0',
    'tool_python_enabled' => defined('STU_EMBER_PY_ENABLED') && STU_EMBER_PY_ENABLED ? '1' : '0',
    'tool_image_enabled' => defined('STU_IMAGE_ENABLED') && !STU_IMAGE_ENABLED ? '0' : '1',
    // 0.7.28: storage per account in MiB for all accounts ('' = no limit); Admin Core > Betrieb.
    'storage_limit_mb' => '',
    // 0.7.82 (P11 C): days until the files Mara made are deleted (0 = never).
    'artifact_retention_days' => '0',
  ];
  $out = [];
  foreach ($defaults as $key => $default) {
    $out[$key] = (string)stu_app_setting_get($pdo, $key, $default);
  }
  return $out;
}

function coreui_admin_get_overview(PDO $pdo, int $actorLevel): void {
  $stats = [
    'users' => coreui_admin_count($pdo, 'SELECT COUNT(*) FROM stu_users WHERE is_guest = 0'),
    'sessions' => coreui_admin_count($pdo, 'SELECT COUNT(*) FROM stu_console_sessions'),
    'messages' => coreui_admin_count($pdo, "SELECT COUNT(*) FROM stu_chat_messages WHERE channel = 'console' AND deleted_at IS NULL"),
    'memories' => coreui_admin_count($pdo, 'SELECT COUNT(*) FROM ember_memories'),
    'lore_chunks' => coreui_admin_count($pdo, 'SELECT COUNT(*) FROM ember_knowledge_chunks'),
    'user_knowledge_chunks' => coreui_admin_count($pdo, 'SELECT COUNT(*) FROM stu_user_knowledge_chunks'),
    'browse_active' => coreui_admin_count($pdo, "SELECT COUNT(*) FROM stu_ember_browse_jobs WHERE status IN ('queued','running')"),
  ];
  $logPath = coreui_admin_log_path();
  $stats['log_bytes'] = is_file($logPath) ? (int)filesize($logPath) : 0;
  stu_json([
    'ok' => true,
    'stats' => $stats,
    'settings' => coreui_admin_setting_rows($pdo),
    'external' => coreui_ai_external_capability($pdo),
    // 0.5.78: whether visitors can be told apart (guest network budget, rate limits).
    'client_address' => ['source' => coreui_client_address_current()['source']],
    'permission_level' => $actorLevel,
    'csrf_token' => stu_csrf_token(),
  ]);
}

if ($method === 'GET') {
  if ($action === 'appearance') {
    if ($actorLevel !== 0) stu_json(['ok'=>false,'error'=>'owner_only'],403);
    stu_json(['ok'=>true,'appearance'=>coreui_appearance_load($pdo)]);
  }
  if ($action === 'overview') coreui_admin_get_overview($pdo, $actorLevel);
  // Host uninstall is a separate root runner, never a PHP shell command.
  if ($action === 'uninstall_status') {
    if ($actorLevel !== 0) stu_json(['ok'=>false, 'error'=>'owner_only'], 403);
    $root = dirname(__DIR__);
    stu_json(['ok'=>true, 'owner'=>true, 'available'=>coreui_uninstall_available($root),
      'queued'=>coreui_uninstall_pending($root), 'csrf_token'=>stu_csrf_token()]);
  }

  if ($action === 'users') {
    $q = trim((string)($_GET['q'] ?? ''));
    $limit = max(1, min(250, (int)($_GET['limit'] ?? 100)));
    $where = '';
    $params = [];
    if ($q !== '') {
      $where = 'WHERE u.username LIKE ? OR c.name LIKE ? OR p.display_name LIKE ?';
      $params = ['%' . $q . '%', '%' . $q . '%', '%' . $q . '%'];
    }
    $st = $pdo->prepare(
      'SELECT u.id, u.username, u.permission_level, u.is_guest, u.banned_until, u.banned_reason, u.created_at, '
      . 'u.chat_seconds_lifetime, p.display_name, p.assistant_name, MAX(c.name) AS character_name, COUNT(DISTINCT s.id) AS session_count, '
      // 0.5.85: active logins for "Alle Geraete abmelden".
      . '(SELECT COUNT(*) FROM stu_auth_sessions a WHERE a.user_id = u.id AND a.revoked_at IS NULL AND a.expires_at > NOW()) AS login_count '
      . 'FROM stu_users u LEFT JOIN stu_characters c ON c.user_id = u.id '
      . 'LEFT JOIN stu_coreui_profiles p ON p.user_id = u.id '
      . 'LEFT JOIN stu_console_sessions s ON s.user_id = u.id ' . $where
      . ' GROUP BY u.id, u.username, u.permission_level, u.is_guest, u.banned_until, u.banned_reason, u.created_at, u.chat_seconds_lifetime, p.display_name, p.assistant_name '
      . 'ORDER BY u.id DESC LIMIT ' . $limit
    );
    $st->execute($params);
    // 0.5.85: own rules per account (tools, limits), the global tool switches,
    // the window steps and, for accounts with a daily limit, what they sent today.
    $policies = coreui_user_policy_all($pdo);
    foreach ($policies as $policyUid => $policy) {
      if ($policy['daily_messages'] !== null) $policies[$policyUid]['used_today'] = coreui_user_policy_used_today($pdo, (int)$policyUid);
    }
    stu_json(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'policies' => $policies,
      'tools' => coreui_operator_runtime_load($pdo), 'policy_ready' => coreui_user_policy_ready($pdo),
      'ctx_choices' => coreui_ai_num_ctx_choices(),
      // 0.6.86: plans (Free, Go, Plus, Pro) per account and what each template writes.
      'plans' => (object)coreui_plan_all($pdo), 'plan_ready' => coreui_plan_ready($pdo),
      'plan_catalog' => coreui_plan_catalog(coreui_ai_num_ctx_choices()),
      // 0.7.28: bytes each account keeps (Settings > Speicher), the limit for all and whether a single one can differ.
      'storage_used' => (object)coreui_files_usage_all($pdo), 'storage_limit_mb' => coreui_files_global_limit_mb($pdo),
      'storage_ready' => coreui_user_policy_storage_ready($pdo)]);
  }

  // 0.5.83: models outside CoreAI and who may use them. Only the Inhaber
  // releases them; installed ones come from Ollama, released ones that are
  // gone from Ollama stay listed so they can be withdrawn.
  if ($action === 'model_access') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $external = [];
    $ollama = true;
    try {
      foreach (coreui_ollama_models() as $m) {
        $name = (string)($m['name'] ?? '');
        if ($name !== '' && !coreui_model_is_coreai($name)) $external[] = $name;
      }
    } catch (RuntimeException $e) {
      $ollama = false;
    }
    // 0.8.15: the external Cores the adapter offers, as "extern:<name>".
    $offered = [];
    foreach ((array)coreui_ai_external_capability($pdo)['models'] as $model) $offered[] = COREUI_PROVIDER_PREFIX . $model;
    $external = array_merge($external, $offered);
    $grants = coreui_model_access_all($pdo);
    foreach ($grants as $names) {
      foreach ($names as $name) {
        if (!in_array($name, $external, true)) $external[] = $name;
      }
    }
    sort($external, SORT_NATURAL | SORT_FLAG_CASE);
    stu_json(['ok' => true, 'models' => $external, 'grants' => (object)$grants, 'ollama' => $ollama,
      'external_offered' => $offered, 'ready' => coreui_model_access_ready($pdo)]);
  }

  // 0.6.82: E-Mail-Versand (SMTP), Inhaber only. Never returns the password.
  if ($action === 'mail_settings') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    stu_json(coreui_admin_mail_state($pdo, (int)$actorId));
  }

  // 0.8.79: free web search fallbacks (Tavily, Ollama), Inhaber only. Never returns a key.
  if ($action === 'websearch_settings') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    stu_json(['ok' => true, 'providers' => coreui_websearch_admin_state($pdo), 'csrf_token' => stu_csrf_token()]);
  }

  // 0.9.15: the Deep Research settings, Inhaber only. The role Cores come from this server's Ollama.
  if ($action === 'deep_research_settings') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $csrf = stu_csrf_token();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    stu_json(['ok' => true, 'deep_research' => coreui_deep_research_admin_state($pdo, coreui_deep_research_installed()), 'csrf_token' => $csrf]);
  }

  // 0.9.17: how long Mara waits for the person in a browser task, Inhaber only.
  if ($action === 'browser_task_settings') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $csrf = stu_csrf_token();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    stu_json(['ok' => true, 'browser_tasks' => coreui_browser_task_admin_state($pdo), 'csrf_token' => $csrf]);
  }

  // 0.9.54: the team bridge for the Inhaber: the setting, the accounts it may open and the opened
  // account's participants and log, without any text. Reading it changes nothing.
  if ($action === 'team_bridge_settings') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $csrf = stu_csrf_token();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    try {
      stu_json(['ok' => true, 'team_bridge' => coreui_team_bridge_admin_state($pdo, $actorLevel, $_SERVER),
        'team_bridge_oauth' => coreui_team_bridge_oauth_admin_state($pdo, $actorLevel), 'csrf_token' => $csrf]);
    } catch (Throwable $e) {
      if (function_exists('stu__log_error')) stu__log_error(['type' => 'team_bridge_admin_failed', 'action' => $action, 'message' => $e->getMessage()]);
      stu_json(['ok' => false, 'error' => 'team_bridge_unavailable', 'csrf_token' => $csrf], 500);
    }
  }

  // 0.9.64: the personal TCI area for every account, Inhaber only: on or off and how many accounts
  // have one. Names, pictures, instructions and conversations stay with each account.
  if ($action === 'personal_tci_settings') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $csrf = stu_csrf_token();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    // 0.9.67: the Cores the owner can give the TCIs (installed on this server; never the image generator).
    stu_json(['ok' => true, 'personal_tci' => coreui_tci_admin_state($pdo) + ['cores' => coreui_admin_tci_cores($pdo,(int)$actorId)], 'csrf_token' => $csrf]);
  }

  // 0.5.94: voice test results (P20.0), Inhaber only. The runs come from
  // scripts/tts-spike.sh; a sample is served only when its run lists it.
  if ($action === 'tts_runs') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $root = coreui_tts_spike_root();
    $runs = coreui_tts_spike_runs($root);
    $asked = (string)($_GET['run'] ?? '');
    $stamp = $asked !== '' ? $asked : ($runs[0]['stamp'] ?? '');
    $report = $stamp !== '' ? coreui_tts_spike_report($root, $stamp) : null;
    if ($asked !== '' && $report === null) stu_json(['ok' => false, 'error' => 'run_not_found'], 404);
    stu_json(['ok' => true, 'runs' => $runs, 'run' => $report === null ? null : coreui_tts_spike_public($report)]);
  }

  if ($action === 'tts_sample') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $path = coreui_tts_spike_sample_path(coreui_tts_spike_root(), (string)($_GET['run'] ?? ''), (string)($_GET['file'] ?? ''));
    if ($path === null) stu_json(['ok' => false, 'error' => 'sample_not_found'], 404);
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: audio/wav');
    header('Content-Length: ' . (string)filesize($path));
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    readfile($path);
    exit;
  }

  // 0.6.37 (P20.5 A): image test results, Inhaber only. The runs come from
  // scripts/image-spike.sh; an image is served only when its run lists it.
  if ($action === 'image_runs') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $root = coreui_image_spike_root();
    $runs = coreui_image_spike_runs($root);
    $asked = (string)($_GET['run'] ?? '');
    $stamp = $asked !== '' ? $asked : ($runs[0]['stamp'] ?? '');
    $report = $stamp !== '' ? coreui_image_spike_report($root, $stamp) : null;
    if ($asked !== '' && $report === null) stu_json(['ok' => false, 'error' => 'run_not_found'], 404);
    stu_json(['ok' => true, 'runs' => $runs, 'run' => $report === null ? null : coreui_image_spike_public($report)]);
  }

  if ($action === 'image_ab_status') {
    if ($actorLevel !== 0) stu_json(['ok'=>false, 'error'=>'owner_only'], 403);
    try {
      $state = coreui_image_ab_locked(static fn(array $state): array => ['state'=>$state]);
      stu_json($state + ['csrf_token'=>stu_csrf_token()]);
    } catch (RuntimeException $e) {
      stu_json(['ok'=>false, 'error'=>'diagnostic_state_unavailable'], 503);
    }
  }

  if ($action === 'image_sample') {
    if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
    $path = coreui_image_spike_image_path(coreui_image_spike_root(), (string)($_GET['run'] ?? ''), (string)($_GET['file'] ?? ''));
    if ($path === null) stu_json(['ok' => false, 'error' => 'image_not_found'], 404);
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: image/png');
    header('Content-Length: ' . (string)filesize($path));
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    readfile($path);
    exit;
  }

  if ($action === 'memories') {
    $q = trim((string)($_GET['q'] ?? ''));
    $scope = strtolower(trim((string)($_GET['scope'] ?? '')));
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 150)));
    $where = [];
    $params = [];
    if ($q !== '') { $where[] = 'm.fact LIKE ?'; $params[] = '%' . $q . '%'; }
    if (in_array($scope, ['global', 'user', 'character'], true)) { $where[] = 'm.scope = ?'; $params[] = $scope; }
    $sql = 'SELECT m.id, m.fact, m.relevance, m.scope, m.user_id, m.character_id, m.created_at, m.updated_at, '
      . 'u.username, c.name AS character_name FROM ember_memories m '
      . 'LEFT JOIN stu_users u ON u.id = m.user_id LEFT JOIN stu_characters c ON c.id = m.character_id '
      . ($where ? ('WHERE ' . implode(' AND ', $where) . ' ') : '')
      . 'ORDER BY m.updated_at DESC, m.id DESC LIMIT ' . $limit;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    stu_json(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
  }

  if ($action === 'lore') {
    $q = trim((string)($_GET['q'] ?? ''));
    $source = trim((string)($_GET['source'] ?? ''));
    $sources = $pdo->query(
      'SELECT source, COUNT(*) AS chunks, MAX(created_at) AS latest FROM ember_knowledge_chunks GROUP BY source ORDER BY source'
    )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $items = [];
    if ($q !== '' || $source !== '') {
      $where = [];
      $params = [];
      if ($q !== '') { $where[] = '(title LIKE ? OR chunk_text LIKE ?)'; $params[] = '%' . $q . '%'; $params[] = '%' . $q . '%'; }
      if ($source !== '') { $where[] = 'source = ?'; $params[] = $source; }
      $st = $pdo->prepare(
        'SELECT id, source, title, chunk_no, chunk_text, created_at FROM ember_knowledge_chunks '
        . 'WHERE ' . implode(' AND ', $where) . ' ORDER BY source, chunk_no LIMIT 100'
      );
      $st->execute($params);
      $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    stu_json(['ok' => true, 'sources' => $sources, 'items' => $items]);
  }

  if ($action === 'logs') {
    $limit = max(1, min(2000, (int)($_GET['limit'] ?? 500)));
    stu_json(['ok' => true, 'lines' => coreui_admin_tail(coreui_admin_log_path(), $limit)]);
  }

  if ($action === 'legal_notices') {
    if ($actorLevel!==0) stu_json(['ok'=>false,'error'=>'owner_only'],403);
    try { stu_json(['ok'=>true,'notices'=>coreui_legal_notice_load()]); }
    catch(Throwable $e) { stu_json(['ok'=>false,'error'=>'legal_notice_unavailable'],503); }
  }

  if ($action === 'audit') {
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));
    $st = $pdo->query(
      'SELECT a.id, a.actor_user_id, u.username AS actor, a.action_name, a.target_type, a.target_id, a.detail_json, a.created_at '
      . 'FROM stu_admin_audit a LEFT JOIN stu_users u ON u.id = a.actor_user_id ORDER BY a.id DESC LIMIT ' . $limit
    );
    stu_json(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'retention'=>coreui_audit_retention_state($pdo)]);
  }

  // 0.9.8 (#453): leftovers of deleted accounts, counts only.
  if ($action === 'account_orphans') {
    if ($actorLevel !== 0) stu_json(['ok'=>false,'error'=>'owner_only'],403);
    try { stu_json(['ok'=>true,'report'=>coreui_account_orphans_report($pdo,dirname(__DIR__))]); }
    catch (Throwable $e) { stu_json(['ok'=>false,'error'=>'account_orphans_unavailable'],503); }
  }
  // 0.9.9 (#453): deleted accounts that came back with a restored backup, counts only. Read only.
  if ($action === 'erasure_ledger') {
    if ($actorLevel !== 0) stu_json(['ok'=>false,'error'=>'owner_only'],403);
    try { stu_json(['ok'=>true,'report'=>coreui_erasure_ledger_report($pdo,false,time())]); }
    catch (Throwable $e) {
      $error=in_array($e->getMessage(),['erasure_ledger_unavailable','erasure_ledger_invalid'],true) ? $e->getMessage() : 'erasure_ledger_report_failed';
      stu_json(['ok'=>false,'error'=>$error],503);
    }
  }

  stu_json(['ok' => false, 'error' => 'unknown_action'], 404);
}

if ($method !== 'POST') stu_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
stu_require_csrf();
$body = stu_read_json_body();

if ($action === 'legal_notices_publish') {
  try {
    $notices=coreui_legal_notice_publish($actorId,$actorLevel,$body['texts'] ?? null,$body['confirm'] ?? null,$body['revision'] ?? null);
    coreui_admin_audit($pdo,$actorId,'legal_notices_publish','app_settings','legal_notices',['languages'=>['de','en']]);
    stu_json(['ok'=>true,'notices'=>$notices]);
  } catch(Throwable $e) {
    $known=['owner_only','legal_notice_confirmation_required','invalid_legal_notice','legal_notice_changed'];
    $error=in_array($e->getMessage(),$known,true) ? $e->getMessage() : 'legal_notice_unavailable';
    stu_json(['ok'=>false,'error'=>$error],$error==='owner_only' ? 403 : 400);
  }
}

if ($action === 'audit_retention_save') {
  try { stu_json(['ok'=>true,'retention'=>coreui_audit_retention_save($pdo,$actorId,$actorLevel,$body['days'] ?? null,$body['confirm'] ?? null,time())]); }
  catch (Throwable $e) {
    $known=['owner_only','invalid_audit_retention','audit_retention_confirmation_required'];
    $error=in_array($e->getMessage(),$known,true) ? $e->getMessage() : 'audit_retention_save_failed';
    stu_json(['ok'=>false,'error'=>$error],$error==='owner_only' ? 403 : 400);
  }
}

if ($action === 'account_orphans_clean') {
  try { stu_json(['ok'=>true,'result'=>coreui_account_orphans_clean($pdo,$actorId,$actorLevel,$body['confirm'] ?? null,$body['after'] ?? null,dirname(__DIR__))]); }
  catch (Throwable $e) {
    $known=['owner_only','orphan_cleanup_confirmation_required','invalid_orphan_cursor','account_file_erasure_migration_required'];
    $error=in_array($e->getMessage(),$known,true) ? $e->getMessage() : 'orphan_cleanup_failed';
    stu_json(['ok'=>false,'error'=>$error],$error==='owner_only' ? 403 : ($error==='orphan_cleanup_failed' ? 500 : 400));
  }
}

if ($action === 'erasure_ledger_redelete') {
  try { stu_json(['ok'=>true,'result'=>coreui_erasure_ledger_redelete($pdo,$actorId,$actorLevel,$body['confirm'] ?? null,$body['after'] ?? null)]); }
  catch (Throwable $e) {
    $code=$e->getMessage();
    if (in_array($code,['erasure_ledger_unavailable','erasure_ledger_invalid','erasure_ledger_full'],true)) stu_json(['ok'=>false,'error'=>$code],503);
    $known=['owner_only','redelete_confirmation_required','invalid_redelete_cursor'];
    if (!in_array($code,$known,true) && function_exists('stu__log_error')) stu__log_error(['type'=>'erasure_ledger_redelete_failed','reason'=>'batch']);
    $error=in_array($code,$known,true) ? $code : 'redelete_failed';
    stu_json(['ok'=>false,'error'=>$error],$error==='owner_only' ? 403 : ($error==='redelete_failed' ? 500 : 400));
  }
}

if ($action === 'appearance_save') {
  if ($actorLevel !== 0) stu_json(['ok'=>false,'error'=>'owner_only'],403);
  try { stu_json(['ok'=>true,'appearance'=>coreui_appearance_save($pdo,$actorId,$actorLevel,$body)]); }
  catch (RuntimeException $e) { stu_json(['ok'=>false,'error'=>$e->getMessage()==='invalid_appearance' ? 'invalid_appearance' : 'appearance_save_failed'],400); }
}

if (in_array($action, ['notice_publish','notice_disable','sessions_revoke'], true)) {
  try { stu_json(coreui_operations_mutate($pdo, $actorId, $actorLevel, $action, $body)); }
  catch (RuntimeException $e) {
    $known = ['invalid_notice','invalid_notice_timer','confirmation_required','current_session_invalid','auth_sessions_unavailable'];
    stu_json(['ok'=>false,'error'=>in_array($e->getMessage(), $known, true) ? $e->getMessage() : 'operation_failed'], 400);
  }
}

// Operator-only, CSRF-protected A/B jobs. The client can drive short polls
// without shell commands, changing the active pGen model or saving test PNGs.
if (in_array($action, ['image_ab_start','image_ab_poll','image_ab_cancel'], true)) {
  if ($actorLevel !== 0) stu_json(['ok'=>false, 'error'=>'owner_only'], 403);
  $http = static fn(string $method, string $path, ?array $payload = null, int $timeout = 10): array
    => coreui_image_http($method, $path, $payload, $timeout);
  $licensed = coreui_generator_license_user_accepted($pdo, $actorId);
  try {
    $result = coreui_image_ab_locked(static function(array $state) use ($action, $licensed, $http): array {
      $next = match ($action) {
        'image_ab_start' => coreui_image_ab_start($state, $http),
        'image_ab_poll' => coreui_image_ab_poll($state, $licensed, $http),
        'image_ab_cancel' => coreui_image_ab_cancel($state, $http),
      };
      return ['state'=>$next];
    });
    if ($action === 'image_ab_start' || $action === 'image_ab_cancel') {
      coreui_admin_audit($pdo, $actorId, $action, 'system', 'image_ab', [
        'model'=>COREUI_IMAGE_AB_MODEL, 'state'=>$result['state'],
      ]);
    }
    stu_json($result);
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    $known = ['diagnostic_already_running', 'diagnostic_request_busy',
      'image_busy', 'image_unavailable', 'diagnostic_storage_unavailable',
      'diagnostic_storage_unsafe'];
    if (!in_array($code, $known, true)) $code = 'diagnostic_failed';
    stu_json(['ok'=>false, 'error'=>$code], in_array($code, [
      'diagnostic_already_running','diagnostic_request_busy','image_busy'], true) ? 409 : 503);
  }
}

if ($action === 'uninstall_request') {
  if ($actorLevel !== 0) stu_json(['ok'=>false, 'error'=>'owner_only'], 403);
  if (($body['confirmation'] ?? '') !== 'COREAI ENTFERNEN') {
    stu_json(['ok'=>false, 'error'=>'uninstall_confirmation_required'], 400);
  }
  $password = (string)($body['password'] ?? '');
  if ($password === '' || strlen($password) > 1024) stu_json(['ok'=>false, 'error'=>'password_required'], 400);
  // Rate-limit password retries even for a previously authenticated owner session.
  stu_start_session();
  $now = time();
  if ((int)($_SESSION['coreai_uninstall_retry_after'] ?? 0) > $now) {
    stu_json(['ok'=>false, 'error'=>'uninstall_rate_limited'], 429);
  }
  $_SESSION['coreai_uninstall_retry_after'] = $now + 4;
  $st = $pdo->prepare('SELECT password_hash FROM stu_users WHERE id=? AND permission_level=0 AND is_guest=0 LIMIT 1');
  $st->execute([$actorId]);
  $storedHash = (string)($st->fetchColumn() ?: '');
  if ($storedHash === '' || !password_verify($password, $storedHash)) {
    stu_json(['ok'=>false, 'error'=>'password_invalid'], 403);
  }
  $root = dirname(__DIR__);
  if (coreui_update_state($root)['running']) stu_json(['ok'=>false, 'error'=>'update_running'], 409);
  if (!coreui_uninstall_available($root)) stu_json(['ok'=>false, 'error'=>'uninstaller_unavailable'], 503);
  // Record explicit consent before the host runner can stop the database.
  coreui_admin_audit($pdo, $actorId, 'coreai_uninstall_confirmed', 'system', 'coreai', ['mode'=>'archive']);
  try {
    coreui_uninstall_queue($root, (int)$actorId);
  } catch (RuntimeException $e) {
    $known = ['uninstall_pending','uninstall_request_busy','uninstall_request_unavailable',
      'uninstaller_unavailable','uninstall_request_unsafe'];
    $code = $e->getMessage();
    stu_json(['ok'=>false, 'error'=>in_array($code, $known, true) ? $code : 'uninstall_request_failed'],
      $code === 'uninstall_pending' ? 409 : 503);
  }
  stu_json(['ok'=>true, 'queued'=>true, 'mode'=>'archive'], 202);
}

if ($action === 'user_create') {
  $email = coreui_account_clean_email((string)($body['username'] ?? ''));
  $password = (string)($body['password'] ?? '');
  $displayName = coreui_account_clean_display_name(
    (string)($body['display_name'] ?? ''),
    coreui_account_default_display_name($email)
  );
  // 0.5.79: new accounts are Admin or Nutzer; Inhaber is never created here.
  $newLevel = (int)($body['permission_level'] ?? COREUI_ROLE_USER) === COREUI_ROLE_ADMIN ? COREUI_ROLE_ADMIN : COREUI_ROLE_USER;
  if (!coreui_account_valid_email($email)) stu_json(['ok' => false, 'error' => 'invalid_username'], 400);
  if (strlen($password) < 12 || strlen($password) > 1024) stu_json(['ok' => false, 'error' => 'invalid_password'], 400);
  if ($actorLevel > 0 && $newLevel <= $actorLevel) stu_json(['ok' => false, 'error' => 'protected_account'], 403);
  try {
    $created = coreui_account_create($pdo, $email, $password, $displayName, $newLevel);
  } catch (RuntimeException $e) {
    if ($e->getMessage() === 'username_taken') stu_json(['ok' => false, 'error' => 'username_taken'], 409);
    if ($e->getMessage() === 'missing_schema_004') stu_json(['ok' => false, 'error' => 'missing_schema_004'], 503);
    if (function_exists('stu__log_error')) {
      stu__log_error(['type' => 'admin_user_create_failed', 'actor' => $actorId, 'message' => $e->getMessage()]);
    }
    stu_json(['ok' => false, 'error' => 'user_create_failed'], 500);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) {
      stu__log_error(['type' => 'admin_user_create_failed', 'actor' => $actorId, 'message' => $e->getMessage()]);
    }
    stu_json(['ok' => false, 'error' => 'user_create_failed'], 500);
  }
  coreui_admin_audit($pdo, $actorId, 'user_create', 'user', (string)$created['user_id'], [
    'permission_level' => $newLevel,
    'display_name' => $displayName,
  ]);
  stu_json(['ok' => true, 'user' => [
    'id' => (int)$created['user_id'],
    'username' => $email,
    'display_name' => $displayName,
    'permission_level' => $newLevel,
    'character_id' => (string)$created['character_id'],
  ]]);
}

if ($action === 'user_update') {
  $targetId = (int)($body['user_id'] ?? 0);
  $requestedLevel = (int)($body['permission_level'] ?? COREUI_ROLE_USER);
  if (!in_array($requestedLevel, COREUI_ROLE_LEVELS, true)) stu_json(['ok' => false, 'error' => 'invalid_role'], 400);
  $newLevel = $requestedLevel;
  $reason = trim((string)($body['banned_reason'] ?? ''));
  if (function_exists('mb_substr')) $reason = mb_substr($reason, 0, 255, 'UTF-8');
  else $reason = substr($reason, 0, 255);
  $untilRaw = trim((string)($body['banned_until'] ?? ''));
  $until = null;
  if ($untilRaw !== '') {
    $ts = strtotime($untilRaw);
    if ($ts === false) stu_json(['ok' => false, 'error' => 'invalid_ban_time'], 400);
    $until = date('Y-m-d H:i:s', $ts);
  }
  if ($targetId <= 0) stu_json(['ok' => false, 'error' => 'invalid_user'], 400);

  $st = $pdo->prepare('SELECT id, username, permission_level, is_guest FROM stu_users WHERE id = ? LIMIT 1');
  $st->execute([$targetId]);
  $target = $st->fetch(PDO::FETCH_ASSOC);
  if (!$target) stu_json(['ok' => false, 'error' => 'user_not_found'], 404);
  // A guest stays a guest (Nutzer level); an admin can only ban or unban it.
  if ((int)($target['is_guest'] ?? 0) === 1 && $newLevel !== COREUI_ROLE_USER) {
    stu_json(['ok' => false, 'error' => 'guest_role_fixed'], 400);
  }
  $oldLevel = (int)$target['permission_level'];
  if ($actorLevel > 0 && ($oldLevel <= $actorLevel || $newLevel <= $actorLevel)) {
    stu_json(['ok' => false, 'error' => 'protected_account'], 403);
  }
  if ($targetId === $actorId && ($newLevel !== $oldLevel || $until !== null)) {
    stu_json(['ok' => false, 'error' => 'self_lockout_blocked'], 409);
  }

  $up = $pdo->prepare('UPDATE stu_users SET permission_level = ?, banned_until = ?, banned_reason = ? WHERE id = ?');
  $up->execute([$newLevel, $until, $until ? $reason : '', $targetId]);
  coreui_admin_audit($pdo, $actorId, 'user_update', 'user', (string)$targetId, [
    'old_level' => $oldLevel,
    'new_level' => $newLevel,
    'banned_until' => $until,
  ]);
  stu_json(['ok' => true]);
}

// 0.5.84: delete an account with everything it owns. The Inhaber deletes
// Admins, Nutzer and Gaeste, an Admin only Nutzer and Gaeste; nobody deletes
// himself or an Inhaber. The account's e-mail must be typed to confirm.
if ($action === 'user_delete') {
  $targetId = (int)($body['user_id'] ?? 0);
  $st = $pdo->prepare('SELECT id, username, permission_level, is_guest FROM stu_users WHERE id = ? LIMIT 1');
  $st->execute([$targetId]);
  $target = $st->fetch(PDO::FETCH_ASSOC);
  if (!$target) stu_json(['ok' => false, 'error' => 'user_not_found'], 404);
  $refusal = coreui_account_delete_refusal($actorId, $actorLevel, $target);
  if ($refusal !== '') stu_json(['ok' => false, 'error' => $refusal], $refusal === 'invalid_user' ? 400 : 403);
  if (!coreui_account_delete_confirmed($target, (string)($body['confirm'] ?? ''))) {
    stu_json(['ok' => false, 'error' => 'delete_confirmation_required'], 400);
  }
  try {
    $deleted = coreui_account_delete($pdo, $targetId);
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    if ($code === 'account_busy') stu_json(['ok' => false, 'error' => 'account_busy'], 409);
    if ($code === 'user_not_found') stu_json(['ok' => false, 'error' => 'user_not_found'], 404);
    if ($code === 'protected_account') stu_json(['ok' => false, 'error' => 'protected_account'], 403);
    if ($code === 'account_file_erasure_migration_required') stu_json(['ok'=>false,'error'=>$code],503);
    if (in_array($code, ['erasure_ledger_unavailable', 'erasure_ledger_invalid', 'erasure_ledger_full'], true)) stu_json(['ok'=>false,'error'=>$code],503);
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'admin_user_delete_failed', 'actor' => $actorId, 'message' => $code]);
    stu_json(['ok' => false, 'error' => 'user_delete_failed'], 500);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'admin_user_delete_failed', 'actor' => $actorId, 'message' => $e->getMessage()]);
    stu_json(['ok' => false, 'error' => 'user_delete_failed'], 500);
  }
  // 0.9.0 (#453): the entry keeps the account number and role, never its name or e-mail.
  coreui_admin_audit($pdo, $actorId, 'user_delete', 'user', (string)$targetId, [
    'role' => coreui_role_name((int)$target['permission_level'], (int)($target['is_guest'] ?? 0) === 1),
    'sessions' => $deleted['sessions_deleted'],
    'messages' => $deleted['messages_deleted'],
    'knowledge' => $deleted['knowledge_sources_deleted'],
    'memories' => $deleted['memories_deleted'],
    'files' => $deleted['files_deleted'],
    'files_queued' => !empty($deleted['files_queued']),
  ]);
  stu_json(['ok' => true, 'deleted' => $deleted]);
}

// 0.5.85: settings per account (BEARBEITEN). Same rules as deleting; on the
// own account only name and e-mail (password and devices stay in Konto).
if (in_array($action, ['user_password', 'user_logout_all', 'user_identity'], true)) {
  $targetId = (int)($body['user_id'] ?? 0);
  $target = $targetId > 0 ? coreui_account_admin_target($pdo, $targetId) : null;
  if ($target === null) stu_json(['ok' => false, 'error' => 'user_not_found'], 404);
  $refusal = coreui_account_manage_refusal($actorId, $actorLevel, $target, $action === 'user_identity');
  if ($refusal !== '') stu_json(['ok' => false, 'error' => $refusal], $refusal === 'invalid_user' ? 400 : 403);
  try {
    if ($action === 'user_password') {
      $ended = coreui_account_set_password($pdo, $targetId, (string)($body['password'] ?? ''));
      coreui_admin_audit($pdo, $actorId, 'user_password_set', 'user', (string)$targetId, ['logins_ended' => $ended]);
      stu_json(['ok' => true, 'logins_ended' => $ended]);
    }
    if ($action === 'user_logout_all') {
      $ended = coreui_account_logout_all($pdo, $targetId);
      coreui_admin_audit($pdo, $actorId, 'user_logout_all', 'user', (string)$targetId, ['logins_ended' => $ended]);
      stu_json(['ok' => true, 'logins_ended' => $ended]);
    }
    $identity = coreui_account_set_identity($pdo, $targetId, (string)($body['display_name'] ?? ''), (string)($body['username'] ?? ''));
    coreui_admin_audit($pdo, $actorId, 'user_identity', 'user', (string)$targetId, [
      'old_username' => (string)$target['username'], 'username' => $identity['username'], 'display_name' => $identity['display_name'],
    ]);
    stu_json(['ok' => true, 'user' => $identity]);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage()], 400);
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    if ($code === 'username_taken') stu_json(['ok' => false, 'error' => 'username_taken'], 409);
    if ($code === 'guest_account') stu_json(['ok' => false, 'error' => 'guest_account'], 400);
    if ($code === 'user_not_found') stu_json(['ok' => false, 'error' => 'user_not_found'], 404);
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'admin_' . $action . '_failed', 'actor' => $actorId, 'message' => $code]);
    stu_json(['ok' => false, 'error' => 'user_settings_failed'], 500);
  }
}

// 0.5.85: own rules of an account: tools now, limits next. Not for the own
// account (the global switches under Betrieb apply there).
if ($action === 'user_policy') {
  $targetId = (int)($body['user_id'] ?? 0);
  $target = $targetId > 0 ? coreui_account_admin_target($pdo, $targetId) : null;
  if ($target === null) stu_json(['ok' => false, 'error' => 'user_not_found'], 404);
  $refusal = coreui_account_manage_refusal($actorId, $actorLevel, $target, false);
  if ($refusal === 'use_account_settings') $refusal = 'own_policy';
  if ($refusal !== '') stu_json(['ok' => false, 'error' => $refusal], $refusal === 'invalid_user' ? 400 : 403);
  $patch = [];
  foreach (['tools', 'daily_messages', 'max_num_ctx', 'storage_mb'] as $key) {
    if (array_key_exists($key, $body)) $patch[$key] = $body[$key];
  }
  try {
    $policy = coreui_user_policy_save($pdo, $targetId, $patch, $actorId, coreui_ai_num_ctx_choices());
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage()], 400);
  } catch (RuntimeException $e) {
    stu_json(['ok' => false, 'error' => in_array($e->getMessage(), ['missing_schema_021', 'missing_schema_039'], true) ? $e->getMessage() : 'user_settings_failed'], 503);
  }
  coreui_admin_audit($pdo, $actorId, 'user_policy', 'user', (string)$targetId, $policy);
  stu_json(['ok' => true, 'policy' => $policy]);
}

// 0.6.86: a plan for an account (Free, Go, Plus, Pro or none). The template writes the same
// rules as the Werkzeuge and Limits sections; the same accounts may be changed as there.
if ($action === 'user_plan') {
  $targetId = (int)($body['user_id'] ?? 0);
  $target = $targetId > 0 ? coreui_account_admin_target($pdo, $targetId) : null;
  if ($target === null) stu_json(['ok' => false, 'error' => 'user_not_found'], 404);
  $refusal = coreui_account_manage_refusal($actorId, $actorLevel, $target, false);
  if ($refusal === 'use_account_settings') $refusal = 'own_policy';
  if ($refusal !== '') stu_json(['ok' => false, 'error' => $refusal], $refusal === 'invalid_user' ? 400 : 403);
  if ((int)($target['is_guest'] ?? 0) === 1) stu_json(['ok' => false, 'error' => 'guest_account'], 400);
  $plan = $body['plan'] ?? null;
  if ($plan === '') $plan = null;
  if ($plan !== null && !is_string($plan)) stu_json(['ok' => false, 'error' => 'invalid_plan'], 400);
  try {
    $result = coreui_plan_apply($pdo, $targetId, $plan, $actorId, coreui_ai_num_ctx_choices());
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage()], 400);
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    stu_json(['ok' => false, 'error' => in_array($code, ['missing_schema_021', 'missing_schema_026', 'missing_schema_031'], true) ? $code : 'user_settings_failed'], 503);
  }
  coreui_admin_audit($pdo, $actorId, 'user_plan', 'user', (string)$targetId, $result);
  stu_json(['ok' => true, 'plan' => $result['plan'], 'policy' => $result['policy']]);
}

if ($action === 'model_access_save') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  $targetId = (int)($body['user_id'] ?? 0);
  $models = $body['models'] ?? null;
  if ($targetId <= 0 || !is_array($models)) stu_json(['ok' => false, 'error' => 'invalid_request'], 400);
  $target = coreui_model_access_account($pdo, $targetId);
  $st = $pdo->prepare('SELECT COUNT(*) FROM stu_users WHERE id = ?');
  $st->execute([$targetId]);
  if ((int)$st->fetchColumn() !== 1) stu_json(['ok' => false, 'error' => 'user_not_found'], 404);
  // Guests stay on the default Core; the Inhaber has every model anyway.
  if ($target['guest']) stu_json(['ok' => false, 'error' => 'guest_core_locked'], 400);
  if ($target['level'] === 0) stu_json(['ok' => false, 'error' => 'owner_has_all'], 400);
  try {
    $saved = coreui_model_access_save($pdo, $targetId, $models, $actorId);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage()], 400);
  } catch (RuntimeException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage()], 503);
  }
  coreui_admin_audit($pdo, $actorId, 'model_access_save', 'user', (string)$targetId, ['models' => $saved]);
  stu_json(['ok' => true, 'models' => $saved]);
}

if ($action === 'memory_upsert') {
  $id = max(0, (int)($body['id'] ?? 0));
  $fact = trim((string)($body['fact'] ?? ''));
  $scope = strtolower(trim((string)($body['scope'] ?? 'global')));
  $relevance = max(1, min(10, (int)($body['relevance'] ?? 5)));
  $userId = (int)($body['user_id'] ?? 0);
  $characterId = trim((string)($body['character_id'] ?? ''));
  $length = function_exists('mb_strlen') ? mb_strlen($fact, 'UTF-8') : strlen($fact);
  if ($length < 3 || $length > COREUI_MEMORY_FACT_MAX_CHARS) stu_json(['ok' => false, 'error' => 'invalid_fact'], 400);
  if (!in_array($scope, ['global', 'user', 'character'], true)) stu_json(['ok' => false, 'error' => 'invalid_scope'], 400);
  if ($scope === 'user' && $userId <= 0) stu_json(['ok' => false, 'error' => 'user_required'], 400);
  if ($scope === 'character' && $characterId === '') stu_json(['ok' => false, 'error' => 'character_required'], 400);
  $normalized = function_exists('mb_strtolower') ? mb_strtolower($fact, 'UTF-8') : strtolower($fact);
  $hash = md5($normalized);
  $memoryUserId = $scope === 'user' ? $userId : null;
  $memoryCharacterId = $scope === 'character' ? $characterId : null;
  if ($id > 0) {
    $st = $pdo->prepare(
      'UPDATE ember_memories SET fact = ?, relevance = ?, scope = ?, user_id = ?, character_id = ?, fact_hash = ?, updated_at = NOW() WHERE id = ?'
    );
    $st->execute([$fact, $relevance, $scope, $memoryUserId, $memoryCharacterId, $hash, $id]);
    if ($st->rowCount() === 0 && coreui_admin_count($pdo, 'SELECT COUNT(*) FROM ember_memories WHERE id = ?', [$id]) === 0) {
      stu_json(['ok' => false, 'error' => 'memory_not_found'], 404);
    }
  } else {
    // 0.8.52: an entry from Admin Core is marked as such (migration 060).
    $st = $pdo->prepare(coreui_memory_origin_ready($pdo)
      ? "INSERT INTO ember_memories (fact, relevance, scope, user_id, character_id, fact_hash, last_used_at, source_kind) VALUES (?, ?, ?, ?, ?, ?, NOW(), 'admin')"
      : 'INSERT INTO ember_memories (fact, relevance, scope, user_id, character_id, fact_hash, last_used_at) VALUES (?, ?, ?, ?, ?, ?, NOW())'
    );
    $st->execute([$fact, $relevance, $scope, $memoryUserId, $memoryCharacterId, $hash]);
    $id = (int)$pdo->lastInsertId();
  }
  coreui_admin_audit($pdo, $actorId, 'memory_upsert', 'memory', (string)$id, ['scope' => $scope]);
  stu_json(['ok' => true, 'id' => $id]);
}

if ($action === 'memory_delete') {
  $id = (int)($body['id'] ?? 0);
  if ($id <= 0) stu_json(['ok' => false, 'error' => 'invalid_id'], 400);
  $st = $pdo->prepare('DELETE FROM ember_memories WHERE id = ?');
  $st->execute([$id]);
  coreui_admin_audit($pdo, $actorId, 'memory_delete', 'memory', (string)$id);
  stu_json(['ok' => true, 'deleted' => $st->rowCount() > 0]);
}

if ($action === 'settings_save') {
  $whitelist = [
    'guest_retention_days', 'registration_enabled', 'guest_enabled', 'guest_message_limit', 'guest_network_guests', 'guest_daily_messages',
    'guest_tool_web_enabled', 'guest_tool_browse_enabled', 'guest_tool_python_enabled', 'guest_tool_image_enabled', 'guest_image_daily_limit',
    'captcha_enabled', 'maintenance_enabled', 'maintenance_message',
    'memory_default_enabled', 'user_system_prompt_max_chars',
    'tool_web_enabled', 'tool_browse_enabled', 'tool_python_enabled', 'tool_image_enabled',
    'storage_limit_mb', 'artifact_retention_days',
  ];
  $incoming = $body['settings'] ?? [];
  if (!is_array($incoming)) stu_json(['ok' => false, 'error' => 'invalid_settings'], 400);
  $saved = [];
  foreach ($whitelist as $key) {
    if (!array_key_exists($key, $incoming)) continue;
    $value = trim((string)$incoming[$key]);
    if (str_ends_with($key, '_enabled')) $value = in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
    if ($key === 'user_system_prompt_max_chars') $value = (string)max(500, min(12000, (int)$value));
    if ($key === 'guest_retention_days') $value = (string)coreui_guest_retention_days($value);
    if ($key === 'guest_message_limit') $value = (string)coreui_guest_limit_normalise($value);
    if ($key === 'guest_network_guests') $value = (string)coreui_guest_network_normalise($value);
    if ($key === 'guest_daily_messages') $value = (string)coreui_guest_daily_normalise($value);
    if ($key === 'guest_image_daily_limit') $value = (string)coreui_guest_image_limit_normalise($value);
    if ($key === 'storage_limit_mb') $value = coreui_files_limit_normalise($value);
    if ($key === 'artifact_retention_days') $value = (string)coreui_artifact_retention_normalise($value);
    if ($key === 'maintenance_message') {
      if (function_exists('mb_substr')) $value = mb_substr($value, 0, 520, 'UTF-8');
      else $value = substr($value, 0, 520);
    }
    stu_app_setting_set($pdo, $key, $value);
    $saved[$key] = $value;
  }
  coreui_admin_audit($pdo, $actorId, 'settings_save', 'app_settings', '', ['keys' => array_keys($saved)]);
  stu_json(['ok' => true, 'settings' => coreui_admin_setting_rows($pdo)]);
}

// 0.8.15: Admin Core > Externer Adapter > ADAPTER SPEICHERN: switch, name, base URL and the offered
// external Cores, all at once (the key has its own button). https, or http only to this machine (a
// local proxy); no login or query in the address. The single Core name of 0.8.11 is replaced.
// Inhaber only: the address decides where his key goes, and the Cores cost his money.
if ($action === 'external_api_save') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  $enabled = in_array(strtolower(trim((string)($body['enabled'] ?? '0'))), ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
  $label = trim((string)preg_replace('~[\x00-\x1f\x7f]+~u', ' ', (string)($body['label'] ?? '')));
  $label = function_exists('mb_substr') ? mb_substr($label, 0, 160, 'UTF-8') : substr($label, 0, 160);
  $baseUrl = trim((string)($body['base_url'] ?? ''));
  if ($baseUrl !== '') {
    $baseUrl = coreui_provider_base_url($baseUrl);
    if ($baseUrl === '') stu_json(['ok' => false, 'error' => 'external_url_requires_https'], 400);
  }
  $models = $body['models'] ?? [];
  if (!is_array($models)) stu_json(['ok' => false, 'error' => 'external_model_invalid'], 400);
  $clean = [];
  foreach ($models as $model) {
    $name = is_string($model) ? coreui_provider_model_name($model) : '';
    if ($name === '') stu_json(['ok' => false, 'error' => 'external_model_invalid', 'model' => is_string($model) ? mb_substr($model, 0, 160, 'UTF-8') : ''], 400);
    if (!in_array($name, $clean, true)) $clean[] = $name;
  }
  if (count($clean) > COREUI_PROVIDER_MODELS_MAX) stu_json(['ok' => false, 'error' => 'external_models_too_many', 'max' => COREUI_PROVIDER_MODELS_MAX], 400);
  $oldExternal = coreui_ai_external_capability($pdo);
  $contexts = $body['contexts'] ?? ((string)$oldExternal['base_url'] === $baseUrl ? $oldExternal['contexts'] : []);
  if (!is_array($contexts)) stu_json(['ok'=>false, 'error'=>'external_context_invalid'], 400);
  foreach ($contexts as $contextModel => $tokens) {
    if (!in_array($contextModel, $clean, true) || coreui_context_tokens($tokens) === null) {
      stu_json(['ok'=>false, 'error'=>'external_context_invalid'], 400);
    }
  }
  $contexts = coreui_provider_contexts($contexts, $clean);
  stu_app_setting_set($pdo, 'external_api_contexts', (string)json_encode($contexts, JSON_UNESCAPED_SLASHES));
  stu_app_setting_set($pdo, 'external_api_enabled', $enabled);
  stu_app_setting_set($pdo, 'external_api_label', $label !== '' ? $label : COREUI_PROVIDER_LABEL_DEFAULT);
  stu_app_setting_set($pdo, 'external_api_base_url', $baseUrl);
  stu_app_setting_set($pdo, 'external_api_models', (string)json_encode($clean, JSON_UNESCAPED_SLASHES));
  stu_app_setting_set($pdo, 'external_api_model', '');
  coreui_admin_audit($pdo, $actorId, 'external_api_save', 'app_settings', 'external_api',
    ['enabled' => $enabled === '1', 'base_url' => $baseUrl, 'models' => $clean]);
  stu_json(['ok' => true, 'external' => coreui_ai_external_capability($pdo)]);
}

// 0.8.15: Admin Core > Externer Adapter > CORES VOM ANBIETER LADEN: the provider's list (GET /models
// with the key; no model is asked anything). Works before the adapter is switched on.
if ($action === 'external_api_models') {
  $list = coreui_provider_list(coreui_ai_external_capability($pdo), coreui_provider_key($pdo));
  coreui_admin_audit($pdo, $actorId, 'external_api_models', 'app_settings', 'external_api',
    ['ok' => !empty($list['ok']), 'reason' => (string)($list['reason'] ?? ''), 'count' => count((array)($list['ids'] ?? []))]);
  stu_json(['ok' => true, 'list' => $list, 'external' => coreui_ai_external_capability($pdo)]);
}

// 0.8.11: Admin Core > Externer Adapter > API-Schlüssel. The Inhaber pastes the key; it is kept
// sealed and never sent back. A key in the server configuration wins and cannot be changed here.
if ($action === 'external_api_key_save' || $action === 'external_api_key_delete') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  if (coreui_provider_server_key() !== '') stu_json(['ok' => false, 'error' => 'external_key_in_server_config'], 409);
  try {
    if ($action === 'external_api_key_save') coreui_provider_key_store($pdo, (string)($body['key'] ?? ''));
    else coreui_provider_key_delete($pdo);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage()], 400);
  }
  coreui_admin_audit($pdo, $actorId, $action, 'app_settings', 'external_api_key');
  stu_json(['ok' => true, 'external' => coreui_ai_external_capability($pdo)]);
}

// 0.8.11: Admin Core > Externer Adapter > Verbindung prüfen. Asks the provider for its model list
// with the server key (no model is asked anything, no tokens); the key never leaves the server.
// 0.8.15: also while the adapter is still switched off; says which offered Cores are not listed.
if ($action === 'external_api_test') {
  $result = coreui_provider_test(coreui_ai_external_capability($pdo), coreui_provider_key($pdo));
  coreui_admin_audit($pdo, $actorId, 'external_api_test', 'app_settings', 'external_api',
    ['ok' => !empty($result['ok']), 'reason' => (string)($result['reason'] ?? ''), 'http_code' => (int)($result['http_code'] ?? 0)]);
  stu_json(['ok' => true, 'test' => $result, 'external' => coreui_ai_external_capability($pdo)]);
}

// 0.6.82: E-Mail-Versand (SMTP) set up in Admin Core, Inhaber only. The server configuration
// (api/config.local.php or COREUI_SMTP_*) always wins and cannot be changed here.
if ($action === 'mail_settings_save' || $action === 'mail_settings_delete' || $action === 'mail_test') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  try {
    if ($action === 'mail_settings_save') {
      $saved = coreui_mail_save($pdo, is_array($body['mail'] ?? null) ? $body['mail'] : []);
      coreui_admin_audit($pdo, (int)$actorId, 'mail_settings_save', 'app_settings', 'mail_smtp', [
        'host' => $saved['host'] ?? '', 'port' => $saved['port'] ?? 0, 'security' => $saved['security'] ?? '',
        'login' => ($saved['user'] ?? '') !== '', 'from' => $saved['from'] ?? '']);
      stu_json(coreui_admin_mail_state($pdo, (int)$actorId));
    }
    if ($action === 'mail_settings_delete') {
      coreui_mail_delete($pdo);
      coreui_admin_audit($pdo, (int)$actorId, 'mail_settings_delete', 'app_settings', 'mail_smtp');
      stu_json(coreui_admin_mail_state($pdo, (int)$actorId));
    }
    // mail_test: one mail to the Inhaber's own address with the configuration that is used.
    $state = coreui_admin_mail_state($pdo, (int)$actorId);
    if ($state['test_address'] === '') stu_json(['ok' => false, 'error' => 'mail_test_no_address'] + $state, 400);
    $error = '';
    // A slow SMTP server must not block the Inhaber's other requests (session lock).
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    try {
      stu_send_mail($state['test_address'], 'CoreAI: Testmail',
        "Der E-Mail-Versand von CoreAI funktioniert.\n\nDiese Testmail wurde in Admin Core > Betrieb > E-Mail-Versand angefordert.\n",
        coreui_mail_effective($pdo));
    } catch (Throwable $e) {
      $error = (string)$e->getMessage();
    }
    coreui_admin_audit($pdo, (int)$actorId, 'mail_test', 'app_settings', 'mail_smtp', ['sent' => $error === '', 'error' => $error]);
    if ($error !== '') {
      if (function_exists('stu__log_error')) stu__log_error(['type' => 'mail_test_failed', 'message' => $error]);
      stu_json(['ok' => false, 'error' => $error, 'message' => coreui_mail_error_text($error)] + $state, 502);
    }
    stu_json(['sent_to' => $state['test_address']] + $state);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage()], 400);
  } catch (RuntimeException $e) {
    $code = $e->getMessage();
    stu_json(['ok' => false, 'error' => $code], $code === 'mail_env_locked' ? 409 : 500);
  }
}

// 0.8.79: free web search fallbacks set up in Admin Core > Betrieb, Inhaber only. The key is
// sealed, never sent back and never written to the audit; a Tavily key is checked with /usage
// (no search credit) and refused when its account has pay-as-you-go switched on.
if ($action === 'websearch_save' || $action === 'websearch_key_delete' || $action === 'websearch_test') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  $provider = strtolower(trim((string)($body['provider'] ?? '')));
  if (!coreui_websearch_provider_valid($provider)) stu_json(['ok' => false, 'error' => 'websearch_provider_invalid'], 400);
  // A slow provider must not block the Inhaber's other requests (session lock).
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    if ($action === 'websearch_save') {
      $newKey = trim((string)($body['key'] ?? '')) !== '';
      coreui_websearch_admin_save($pdo, $provider, ['enabled' => ($body['enabled'] ?? false) === true,
        'cap' => $body['cap'] ?? null, 'key' => (string)($body['key'] ?? '')]);
      $saved = coreui_websearch_admin_state($pdo)[$provider];
      coreui_admin_audit($pdo, (int)$actorId, 'websearch_save', 'app_settings', 'websearch_' . $provider,
        ['enabled' => $saved['enabled'], 'cap' => $saved['cap'], 'key_changed' => $newKey]);
      stu_json(['ok' => true, 'providers' => coreui_websearch_admin_state($pdo), 'csrf_token' => stu_csrf_token()]);
    }
    if ($action === 'websearch_key_delete') {
      coreui_websearch_admin_delete_key($pdo, $provider);
      coreui_admin_audit($pdo, (int)$actorId, 'websearch_key_delete', 'app_settings', 'websearch_' . $provider);
      stu_json(['ok' => true, 'providers' => coreui_websearch_admin_state($pdo), 'csrf_token' => stu_csrf_token()]);
    }
    $test = coreui_websearch_admin_test($pdo, $provider);
    coreui_admin_audit($pdo, (int)$actorId, 'websearch_test', 'app_settings', 'websearch_' . $provider,
      ['ok' => !empty($test['ok']), 'error' => (string)($test['error'] ?? '')]);
    stu_json(['ok' => true, 'test' => $test, 'providers' => coreui_websearch_admin_state($pdo), 'csrf_token' => stu_csrf_token()]);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage(), 'providers' => coreui_websearch_admin_state($pdo)], 400);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'websearch_admin_failed', 'action' => $action, 'message' => $e->getMessage()]);
    stu_json(['ok' => false, 'error' => 'websearch_failed'], 500);
  }
}

// 0.9.17: the browser task settings, Inhaber only. A setting in api/config.local.php is never stored;
// the audit names the settings that changed, never their values.
if ($action === 'browser_task_save' || $action === 'browser_task_reset') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  $csrf = stu_csrf_token();
  $errors = [];
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    if ($action === 'browser_task_reset') {
      $changed = array_keys(coreui_browser_task_saved($pdo)['values']);
      coreui_browser_task_put($pdo, null);
      coreui_admin_audit($pdo, (int)$actorId, 'browser_task_reset', 'app_settings', COREUI_BROWSER_TASK_ROW, ['changed' => $changed]);
      stu_json(['ok' => true, 'browser_tasks' => coreui_browser_task_admin_state($pdo), 'csrf_token' => $csrf]);
    }
    $in = is_array($body['values'] ?? null) ? $body['values'] : [];
    $changed = coreui_browser_task_admin_save($pdo, $in, $errors);
    coreui_admin_audit($pdo, (int)$actorId, 'browser_task_save', 'app_settings', COREUI_BROWSER_TASK_ROW, ['changed' => $changed]);
    stu_json(['ok' => true, 'browser_tasks' => coreui_browser_task_admin_state($pdo), 'csrf_token' => $csrf]);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage(), 'fields' => (object)$errors, 'csrf_token' => $csrf], 400);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'browser_task_admin_failed', 'action' => $action, 'message' => $e->getMessage()]);
    stu_json(['ok' => false, 'error' => 'browser_task_failed', 'csrf_token' => $csrf], 500);
  }
}

// 0.9.64: the Inhaber switches the personal TCI area on or off for every account (stu_admin_audit
// 'personal_tci_settings'). Switched off, no TCI answers and none can be made; each account can still
// delete its own. 0.9.67: and chooses the Core every TCI answers with ('core': '' = the standard Core); the
// accounts have no Core choice in the TCI's chat.
if ($action === 'personal_tci_save') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  $enabled = $body['enabled'] ?? null;
  $core = array_key_exists('core', $body) ? $body['core'] : null;
  if (!is_bool($enabled) || ($core !== null && !is_string($core))) {
    stu_json(['ok' => false, 'error' => 'invalid_input', 'csrf_token' => $csrf], 400);
  }
  try {
    if (!coreui_tci_schema_ready($pdo)) stu_json(['ok' => false, 'error' => 'migration_required', 'csrf_token' => $csrf], 503);
    $core = $core !== null ? trim($core) : null;
    // A new Core must be installed or offered by the configured API; saved choices survive temporary outages.
    if ($core !== null && $core !== '' && $core !== coreui_tci_settings($pdo)['core']) {
      $names = array_column(coreui_admin_tci_cores($pdo,(int)$actorId), 'name');
      if (!coreui_tci_core_valid($core) || !in_array($core, $names, true)) {
        stu_json(['ok' => false, 'error' => $names === [] ? 'core_list_unavailable' : 'invalid_core', 'csrf_token' => $csrf], 400);
      }
    }
    coreui_tci_settings_save($pdo, $enabled, $core);
    $saved = coreui_tci_settings($pdo);
    coreui_admin_audit($pdo, (int)$actorId, 'personal_tci_settings', 'app_settings', COREUI_TCI_SETTING,
      ['enabled' => $enabled, 'core' => $saved['core'] !== '' ? $saved['core'] : 'standard']);
    stu_json(['ok' => true, 'personal_tci' => coreui_tci_admin_state($pdo) + ['cores' => coreui_admin_tci_cores($pdo,(int)$actorId)], 'csrf_token' => $csrf]);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => 'invalid_core', 'csrf_token' => $csrf], 400);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'personal_tci_admin_failed', 'action' => $action, 'message' => get_class($e)]);
    stu_json(['ok' => false, 'error' => 'personal_tci_failed', 'csrf_token' => $csrf], 500);
  }
}

// 0.9.54: the team bridge for the Inhaber: which account it is open for, the pause and the limits.
// The service logs the change with counts only (stu_admin_audit 'team_bridge_settings').
// 0.9.56: and the access from outside, released only after the security check; the request is passed
// in so the check can say whether it came over HTTPS and to the installation's host.
if ($action === 'team_bridge_save') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    stu_json(['ok' => true, 'team_bridge' => coreui_team_bridge_admin_save($pdo, (int)$actorId, $actorLevel, $body['team_bridge'] ?? null, $_SERVER),
      'csrf_token' => $csrf]);
  } catch (CoreuiTeamBridgeError $e) {
    stu_json(['ok' => false, 'error' => $e->reason, 'csrf_token' => $csrf], $e->status);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'team_bridge_admin_failed', 'action' => $action, 'message' => $e->getMessage()]);
    stu_json(['ok' => false, 'error' => 'team_bridge_failed', 'csrf_token' => $csrf], 500);
  }
}

// 0.9.57: the clients the team bridge's OAuth sign-in lets in, edited by the Inhaber only (stu_admin_audit
// 'team_bridge_oauth_clients', with their number only), and the check of one client's metadata document:
// CoreAI fetches it (public HTTPS addresses only) and shows what it says beside the list. 0.9.62: the
// owner empties the list of the last sign-in attempts (stu_admin_audit 'team_bridge_oauth_attempts_clear').
if ($action === 'team_bridge_oauth_save' || $action === 'team_bridge_oauth_check' || $action === 'team_bridge_oauth_attempts_clear') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  $csrf = stu_csrf_token();
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    if ($action === 'team_bridge_oauth_save' || $action === 'team_bridge_oauth_attempts_clear') {
      if ($action === 'team_bridge_oauth_save') coreui_team_bridge_oauth_clients_save($pdo, (int)$actorId, $actorLevel, $body['clients'] ?? null);
      else coreui_team_bridge_oauth_attempts_clear($pdo, (int)$actorId, $actorLevel);
      stu_json(['ok' => true, 'team_bridge_oauth' => coreui_team_bridge_oauth_admin_state($pdo, $actorLevel), 'csrf_token' => $csrf]);
    }
    stu_json(['ok' => true, 'check' => coreui_team_bridge_oauth_client_check($pdo, $actorLevel, $body['client_id'] ?? null), 'csrf_token' => $csrf]);
  } catch (CoreuiTeamBridgeError $e) {
    stu_json(['ok' => false, 'error' => $e->reason, 'csrf_token' => $csrf], $e->status);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'team_bridge_admin_failed', 'action' => $action, 'message' => $e->getMessage()]);
    stu_json(['ok' => false, 'error' => 'team_bridge_failed', 'csrf_token' => $csrf], 500);
  }
}

// 0.9.15: Deep Research settings, Inhaber only. A setting in api/config.local.php is never stored;
// the audit names the settings that changed, never their values.
if ($action === 'deep_research_save' || $action === 'deep_research_reset') {
  if ($actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);
  $csrf = stu_csrf_token();
  $errors = [];
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  try {
    if ($action === 'deep_research_reset') {
      $changed = array_keys(coreui_deep_research_saved($pdo)['values']);
      coreui_deep_research_put($pdo, null);
      coreui_admin_audit($pdo, (int)$actorId, 'deep_research_reset', 'app_settings', COREUI_DEEP_RESEARCH_ROW, ['changed' => $changed]);
      stu_json(['ok' => true, 'deep_research' => coreui_deep_research_admin_state($pdo, coreui_deep_research_installed()), 'csrf_token' => $csrf]);
    }
    $in = is_array($body['values'] ?? null) ? $body['values'] : [];
    // Ollama is asked only when a role Core changes.
    $saved = coreui_deep_research_saved($pdo)['values'];
    $asks = false;
    foreach (['STU_DEEP_RESEARCH_LEAD_MODEL', 'STU_DEEP_RESEARCH_WORKER_MODEL', 'STU_DEEP_RESEARCH_CITATION_MODEL'] as $key) {
      if (array_key_exists($key, $in) && is_string($in[$key]) && trim($in[$key]) !== '' && trim($in[$key]) !== ($saved[$key] ?? '')) $asks = true;
    }
    $installed = $asks ? coreui_deep_research_installed() : null;
    $changed = coreui_deep_research_admin_save($pdo, $in, $installed, $errors);
    coreui_admin_audit($pdo, (int)$actorId, 'deep_research_save', 'app_settings', COREUI_DEEP_RESEARCH_ROW, ['changed' => $changed]);
    stu_json(['ok' => true, 'deep_research' => coreui_deep_research_admin_state($pdo, $installed ?? coreui_deep_research_installed()), 'csrf_token' => $csrf]);
  } catch (InvalidArgumentException $e) {
    stu_json(['ok' => false, 'error' => $e->getMessage(), 'fields' => (object)$errors, 'csrf_token' => $csrf], 400);
  } catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'deep_research_admin_failed', 'action' => $action, 'message' => $e->getMessage()]);
    stu_json(['ok' => false, 'error' => 'deep_research_failed', 'csrf_token' => $csrf], 500);
  }
}

if ($action === 'logs_clear') {
  $file = coreui_admin_log_path();
  $removed = count(coreui_admin_tail($file, 2000));
  if (is_file($file) && file_put_contents($file, '', LOCK_EX) === false) {
    stu_json(['ok' => false, 'error' => 'log_clear_failed'], 500);
  }
  coreui_admin_audit($pdo, $actorId, 'logs_clear', 'log', 'stu_error.log', ['visible_lines' => $removed]);
  stu_json(['ok' => true, 'removed' => $removed]);
}

stu_json(['ok' => false, 'error' => 'unknown_action'], 404);
