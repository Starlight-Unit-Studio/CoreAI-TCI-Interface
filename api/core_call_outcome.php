<?php
declare(strict_types=1);

/**
 * #374 (0.9.25): how a Core call ended, for local Ollama and an external OpenAI-compatible API alike (pure).
 *
 * A call that brought no answer text has exactly one class here. The work loop, the first streamed answer, the
 * work view and the run's status use the same class, so a refused, rate limited or cut call is never reported as
 * "no evaluable answer", as an invalid work decision, or as completed. Only HTTP status codes, curl error numbers,
 * the provider's end reason, counts and fixed words are read; no provider text is kept or shown.
 *
 * Retry policy (COREUI_CORE_CALL_RETRY). CoreAI sends a Core call again on its own in two cases only:
 *  - once, a completed and successful but blank answer of an external Core after a tool step (empty, reasoning
 *    only, or the output limit used up before any answer text): coreui_core_call_retry_allowed();
 *  - once, a first streamed answer whose connection was lost before any text arrived, through the reply path
 *    (ember_stream_failure_plan() 'sync_fallback').
 * Never after HTTP 429, a refused or missing API key, a context overflow, any other HTTP error, an error envelope,
 * a timeout, a lost connection inside the work loop, a filtered or cut answer, a full model queue or a
 * cancellation: another request would cost time (and, with an external API, money) without changing the cause.
 */

/** Every class of a Core call without answer text, and what CoreAI does on its own about it. */
const COREUI_CORE_CALL_RETRY = [
  'cancelled' => 'never',
  'model_queue_timeout' => 'never',
  'provider_credentials_missing' => 'never',
  'provider_rate_limited' => 'never',
  'provider_auth_refused' => 'never',
  'provider_context_exceeded' => 'never',
  'provider_http_error' => 'never',
  'provider_error' => 'never',
  'core_timeout' => 'never',
  'transport_error' => 'never',
  'output_incomplete' => 'never',
  'output_filtered' => 'never',
  'output_limit_reached' => 'once_external',
  'reasoning_only' => 'once_external',
  'empty_output' => 'once_external',
];

/** The classes in which the Core answered, only without text. The others end a work run at once. */
const COREUI_CORE_CALL_BLANK = ['output_limit_reached', 'reasoning_only', 'empty_output'];

/** End reasons of a provider's content filter (OpenAI, Azure, Gemini and compatible gateways). */
const COREUI_CORE_CALL_FILTER_REASONS = ['content_filter', 'content_filtered', 'safety', 'recitation', 'blocklist',
  'prohibited_content', 'spii', 'refusal'];

/** End reasons of an exhausted output budget. */
const COREUI_CORE_CALL_LIMIT_REASONS = ['length', 'max_tokens', 'token_limit', 'model_length'];

/** Whether a provider's error message says the request does not fit its context window (pure). */
function coreui_core_call_context_exceeded(string $message): bool {
  $text = strtolower(substr($message, 0, 4096));
  if (trim($text) === '') return false;
  return preg_match('~context[_ ]length[_ ]exceeded|maximum context length|context (?:length|window)[^\n]{0,60}'
    . '(?:exceed|too (?:small|long|large)|is not enough)|exceeds? (?:the )?(?:model\'?s? )?(?:maximum )?context'
    . '|input length exceeds|prompt is too long|input is too long|too large for (?:the )?model with'
    . '|input token count[^\n]{0,40}exceeds|reduce the length of the (?:messages|prompt|input)'
    . '|maximum number of tokens allowed~', $text) === 1;
}

/** The provider's own context limit from that message, in tokens (pure); 0 when it names none. */
function coreui_core_call_context_limit(string $message): int {
  $text = strtolower(substr($message, 0, 4096));
  $patterns = [
    '~maximum context length (?:is|of) (\d[\d,._]{2,12})~',
    '~(\d[\d,._]{2,12}) (?:tokens? )?maximum context length~',
    '~> ?(\d[\d,._]{2,12}) (?:tokens? )?maximum~',
    '~maximum number of tokens allowed[^\d]{0,6}(\d[\d,._]{2,12})~',
    '~context (?:length|window)(?: (?:is|of))?[^\d\n]{0,8}(\d[\d,._]{2,12})~',
  ];
  foreach ($patterns as $pattern) {
    if (preg_match($pattern, $text, $m) !== 1) continue;
    $tokens = (int)preg_replace('~\D~', '', $m[1]);
    if ($tokens >= 256 && $tokens <= 100000000) return $tokens;
  }
  return 0;
}

/**
 * The wait a provider names in Retry-After (RFC 9110: seconds or an HTTP date) or retry-after-ms, in whole
 * seconds (pure); 0 when it names none or an unusable one. At most one day.
 */
function coreui_core_call_retry_after(string $value, int $now = 0, bool $milliseconds = false): int {
  $value = trim($value);
  if ($value === '' || strlen($value) > 64) return 0;
  if (preg_match('~^\d{1,9}(?:\.\d{1,3})?$~D', $value) === 1) {
    $seconds = (int)ceil((float)$value / ($milliseconds ? 1000 : 1));
  } elseif (!$milliseconds && preg_match('~^[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT$~D', $value) === 1) {
    $at = strtotime($value);
    $seconds = $at === false ? 0 : $at - ($now > 0 ? $now : time());
  } else {
    return 0;
  }
  return $seconds > 0 ? min(86400, $seconds) : 0;
}

/**
 * A curl header callback that keeps only the provider's Retry-After wait (in $state->retry_after_s). Returns the
 * header's length as curl needs it. No other header is kept.
 */
function coreui_core_call_header_reader(object $state): callable {
  $state->retry_after_s = 0;
  return static function ($handle, string $header) use ($state): int {
    $at = strpos($header, ':');
    if ($at !== false && $at <= 32) {
      $name = strtolower(trim(substr($header, 0, $at)));
      if ($name === 'retry-after' || ($name === 'retry-after-ms' && $state->retry_after_s === 0)) {
        $wait = coreui_core_call_retry_after(substr($header, $at + 1), 0, $name === 'retry-after-ms');
        if ($wait > 0) $state->retry_after_s = $wait;
      }
    }
    return strlen($header);
  };
}

/**
 * The class of a Core call that brought no usable answer text (pure), '' when its report says nothing (offline
 * callers). $call is the snapshot of ember_agent_followup_last_call(): provider, http_code, transport_ok,
 * done_seen, done, curl_errno, done_reason, content_chars, thinking_chars, and the call's own findings:
 * call_error (a class decided before or without a response), api_error (an error envelope with HTTP 2xx),
 * error_type ('provider_context_exceeded' read from the provider's error message).
 */
function coreui_core_call_failure(array $call): string {
  if ($call === []) return '';
  $kind = (string)($call['call_error'] ?? '');
  if (array_key_exists($kind, COREUI_CORE_CALL_RETRY)) return $kind;
  $code = (int)($call['http_code'] ?? 0);
  $errno = (int)($call['curl_errno'] ?? 0);
  if ($errno === 42) return 'cancelled'; // CURLE_ABORTED_BY_CALLBACK: CoreAI's own cancel check stopped it
  if ($code === 429) return 'provider_rate_limited';
  if ($code === 401 || $code === 403) return 'provider_auth_refused';
  if (($call['error_type'] ?? '') === 'provider_context_exceeded') return 'provider_context_exceeded';
  if ($code >= 400) return 'provider_http_error';
  if ($errno === 28) return 'core_timeout';
  if ($errno !== 0 || $code === 0) return 'transport_error';
  if ($code < 200 || $code >= 300) return 'provider_http_error';
  if (!empty($call['api_error'])) return 'provider_error';
  if (empty($call['transport_ok']) || empty($call['done_seen']) || empty($call['done'])) return 'output_incomplete';
  $reason = strtolower(trim((string)($call['done_reason'] ?? '')));
  if (in_array($reason, COREUI_CORE_CALL_FILTER_REASONS, true)) return 'output_filtered';
  // A completed call that did write text is no failed call; what became of its text is decided elsewhere.
  if ((int)($call['content_chars'] ?? 0) > 0) return '';
  if (in_array($reason, COREUI_CORE_CALL_LIMIT_REASONS, true)) return 'output_limit_reached';
  return (int)($call['thinking_chars'] ?? 0) > 0 ? 'reasoning_only' : 'empty_output';
}

/** Whether a class ends a work run at once (pure): every failure except an answer that only lacked text. */
function coreui_core_call_failure_stops(string $failure): bool {
  return array_key_exists($failure, COREUI_CORE_CALL_RETRY) && !in_array($failure, COREUI_CORE_CALL_BLANK, true);
}

/**
 * The one automatic re-request of a Core call (pure): a completed, successful, blank answer of an external Core.
 * Its end reason must be a normal one (stop, none, or the output limit); a filter, an error envelope, any HTTP
 * error or transport failure never qualifies.
 */
function coreui_core_call_retry_allowed(array $call): bool {
  $failure = coreui_core_call_failure($call);
  $code = (int)($call['http_code'] ?? 0);
  return (COREUI_CORE_CALL_RETRY[$failure] ?? 'never') === 'once_external'
    && ($call['provider'] ?? '') === 'external'
    && $code >= 200 && $code < 300 && !empty($call['transport_ok'])
    && !empty($call['done_seen']) && !empty($call['done'])
    && (int)($call['curl_errno'] ?? 0) === 0
    && in_array((string)($call['done_reason'] ?? ''), ['', 'stop', 'length'], true);
}

/**
 * The class of a first streamed answer that failed (pure), from console_stream_ollama()'s result: its own
 * failure word ('provider', 'timeout', 'transport', 'incomplete', 'cancelled'), the HTTP status, error_type and
 * call_error. '' for a stream without failure.
 */
function coreui_core_call_stream_failure(array $acc): string {
  $kind = (string)($acc['call_error'] ?? '');
  if (array_key_exists($kind, COREUI_CORE_CALL_RETRY)) return $kind;
  $failure = (string)($acc['failure'] ?? '');
  $code = (int)($acc['http_code'] ?? 0);
  return match ($failure) {
    'cancelled' => 'cancelled',
    'timeout' => 'core_timeout',
    'transport' => 'transport_error',
    'incomplete' => 'output_incomplete',
    'provider' => $code === 429 ? 'provider_rate_limited'
      : (($code === 401 || $code === 403) ? 'provider_auth_refused'
        : (($acc['error_type'] ?? '') === 'provider_context_exceeded' ? 'provider_context_exceeded'
          : ($code >= 400 ? 'provider_http_error' : 'provider_error'))),
    default => '',
  };
}

/** A count of tokens the German way: 131.072 (pure). */
function coreui_core_call_tokens(int $tokens): string {
  return number_format(max(0, $tokens), 0, ',', '.');
}

/** A wait in words: "etwa 30 Sekunden", "etwa 2 Minuten" (pure). */
function coreui_core_call_wait_text(int $seconds): string {
  if ($seconds < 120) return 'etwa ' . $seconds . ($seconds === 1 ? ' Sekunde' : ' Sekunden');
  $minutes = (int)ceil($seconds / 60);
  return 'etwa ' . $minutes . ' Minuten';
}

/**
 * Mara's own explanation of a class (pure, German, first person). Names the cause, the HTTP status where one
 * came, the provider's wait and context limit where it named them, and that nothing was sent again. $hint is
 * fixed guidance for a local Ollama failure (coreui_ollama_error_hint), never provider text.
 */
function coreui_core_call_failure_text(string $failure, array $call, string $hint = ''): string {
  $external = ($call['provider'] ?? '') === 'external';
  $code = (int)($call['http_code'] ?? 0);
  $http = $code >= 400 ? ' (HTTP ' . $code . ')' : '';
  $hint = trim($hint) !== '' ? ' ' . trim($hint) : '';
  $notAgain = ' Ich habe die Anfrage nicht erneut gesendet, damit keine doppelte Anfrage entsteht.';
  $notRestarted = ' Ich habe die Anfrage nicht automatisch neu gestartet.';
  $later = ' Bitte versuche es gleich noch einmal.';
  $adapter = 'in Admin Core unter „Externer Adapter“';
  switch ($failure) {
    case 'provider_rate_limited':
      $wait = max(0, (int)($call['retry_after_s'] ?? 0));
      return ($external ? 'Der externe Anbieter meldet zu viele Anfragen' : 'Mein Core meldet zu viele gleichzeitige Anfragen')
        . $http . '.' . ($wait > 0 ? ' ' . ($external ? 'Er' : 'Ollama') . ' nennt eine Wartezeit von '
          . coreui_core_call_wait_text($wait) . '.' : '')
        . $notAgain . ($wait > 0 ? ' Bitte versuche es nach dieser Wartezeit noch einmal.' : $later);
    case 'provider_auth_refused':
      if (!$external) return 'Mein Core hat den Zugriff abgelehnt' . $http . '.' . $notRestarted;
      return 'Der externe Anbieter hat ' . ($code === 403 ? 'den Zugriff mit diesem API-Schlüssel' : 'den API-Schlüssel')
        . ' abgelehnt' . $http . '.' . $notAgain . ' Der Inhaber kann den Schlüssel ' . $adapter . ' prüfen.';
    case 'provider_credentials_missing':
      return 'Für den gewählten externen Core ist kein lesbarer API-Schlüssel mehr hinterlegt. Ich habe die Anfrage '
        . 'deshalb nicht gesendet und auch nicht still an einen anderen Core gegeben. Der Inhaber kann den Schlüssel '
        . $adapter . ' neu eintragen.';
    case 'provider_context_exceeded':
      $limit = max(0, (int)($call['provider_context_tokens'] ?? 0));
      $shown = max(0, (int)($call['context_window'] ?? 0));
      $text = ($external ? 'Der externe Anbieter meldet, dass die Anfrage sein Kontextfenster überschreitet'
        : 'Ollama meldet, dass die Anfrage das Kontextfenster meines Cores überschreitet') . $http . '.';
      if ($limit > 0) $text .= ' ' . ($external ? 'Er' : 'Ollama') . ' nimmt höchstens ' . coreui_core_call_tokens($limit) . ' Tokens an.';
      if ($shown > 0 && $shown !== $limit) {
        $text .= ' In CoreAI ' . ($external ? 'ist für diesen Core' : 'ist') . ' ein Kontextfenster von '
          . coreui_core_call_tokens($shown) . ' Tokens eingetragen.';
      }
      $text .= ' Ich habe die Anfrage nicht gekürzt erneut gesendet.';
      return $text . ($external && $limit > 0 && $shown > $limit
        ? ' Der Inhaber kann das Kontextfenster dieses Cores ' . $adapter . ' an den Anbieter anpassen.'
        : ' Ein neuer Chat oder eine kürzere Anfrage passt wieder hinein.');
    case 'provider_http_error':
      return $external
        ? 'Der externe Anbieter hat meine Anfrage abgelehnt' . $http . '.' . $notAgain . $later
        : 'Mein Core hat die Anfrage mit einem Fehler beendet' . $http . '.' . $hint . $notRestarted . $later;
    case 'provider_error':
      return $external
        ? 'Der externe Anbieter hat statt einer Antwort einen Fehler gemeldet.' . $notAgain . $later
        : 'Mein Core hat statt einer Antwort einen Fehler gemeldet.' . $hint . $notRestarted . $later;
    case 'core_timeout':
      return 'Mein Core hat zu lange keine Antwort geliefert, deshalb habe ich die Anfrage beendet.'
        . $notRestarted . ' Bitte versuche es noch einmal.';
    case 'transport_error':
      return $external
        ? 'Ich konnte den externen Anbieter nicht erreichen.' . $notAgain . $later
        : 'Ich konnte meinen lokalen Core nicht erreichen; Ollama antwortet gerade nicht.' . $notRestarted . $later;
    case 'model_queue_timeout':
      return 'Mein Core war die ganze Wartezeit über mit einer anderen Aufgabe belegt. Ich habe nicht länger gewartet '
        . 'und die Anfrage nicht gesendet.' . $later;
    case 'output_incomplete':
      return 'Die Antwort meines Cores kam nicht vollständig an.' . $notRestarted . $later;
    case 'output_filtered':
      return ($external ? 'Der Inhaltsfilter des externen Anbieters hat meine Antwort zurückgehalten.'
        : 'Mein Core hat die Antwort zurückgehalten.') . $notAgain;
    case 'output_limit_reached':
      return 'Mein Core hat sein Ausgabelimit erreicht, bevor ein Antworttext kam.';
    case 'reasoning_only':
      return 'Mein Core hat nur nachgedacht und keinen Antworttext geliefert.';
    case 'empty_output':
      return 'Mein Core hat eine leere Antwort geliefert.';
    case 'cancelled':
      return 'Die Anfrage wurde abgebrochen.';
  }
  return '';
}

/** The work view's details of a failed call (pure): numbers, status codes and fixed words only. */
function coreui_core_call_failure_meta(string $failure, array $call, int $step = 0): array {
  $provider = (string)($call['provider'] ?? '');
  $reason = (string)($call['done_reason'] ?? '');
  $meta = ['reason'=>array_key_exists($failure, COREUI_CORE_CALL_RETRY) ? $failure : 'core_call_failed',
    'provider'=>in_array($provider, ['external','ollama'], true) ? $provider : 'unknown',
    'http_code'=>max(0, min(599, (int)($call['http_code'] ?? 0))),
    'curl_errno'=>max(0, min(999, (int)($call['curl_errno'] ?? 0)))];
  if ($step > 0) $meta['step'] = $step;
  if (preg_match('~^[a-zA-Z0-9_ -]{1,48}$~D', $reason) === 1) $meta['done_reason'] = $reason;
  foreach (['retry_after_s', 'provider_context_tokens', 'prompt_eval_count', 'eval_count',
      'content_chars', 'thinking_chars'] as $key) {
    $value = (int)($call[$key] ?? 0);
    if ($value > 0) $meta[$key] = $value;
  }
  // The window CoreAI planned the call with, next to the provider's own limit ("Kontextfenster (Tokens)").
  if ($failure === 'provider_context_exceeded' && (int)($call['context_window'] ?? 0) > 0) {
    $meta['context_tokens'] = (int)$call['context_window'];
  }
  return $meta;
}
