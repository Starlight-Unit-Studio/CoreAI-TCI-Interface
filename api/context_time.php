<?php
declare(strict_types=1);

/*
 * CoreAI 0.8.53: time in Mara's context. A moment from the database as Mara reads it in the prompt,
 * in the person's time zone (the browser's zone in the private chat, see ember_tz()):
 *   "heute 14:05", "gestern 21:40", "Mo 01.12.2026 09:12" for a line of the conversation,
 *   "01.12.2026" for the day a source or file last changed.
 * Times come in as UNIX timestamps (UNIX_TIMESTAMP() of the column), which are right whether the
 * database writes NOW() in UTC (container) or in local time (native install). "heute" and "gestern"
 * count from the instant of the turn (ember_turn_clock()), so both prompts of one turn read the same.
 */

const COREUI_CONTEXT_WEEKDAYS = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];

/**
 * The person's time zone for the prompt (ember_tz()); outside the chat (an export, where chat.php is
 * not loaded) PHP's own zone as before. An unknown zone falls back to UTC.
 */
function coreui_context_zone(?string $tz = null): DateTimeZone {
  $name = $tz ?? (function_exists('ember_tz') ? ember_tz() : date_default_timezone_get());
  try {
    return new DateTimeZone($name !== '' ? $name : 'UTC');
  } catch (Throwable $e) {
    return new DateTimeZone('UTC');
  }
}

/** The instant of this turn (the same for every prompt built in it). */
function coreui_context_now(): int {
  return function_exists('ember_turn_clock') ? ember_turn_clock() : time();
}

/** A database timestamp as an int, or null when there is none (pure). */
function coreui_context_ts($ts): ?int {
  if (!is_numeric($ts) || (float)$ts <= 0) return null;
  return (int)floor((float)$ts);
}

/**
 * "Mo 01.12.2026 09:12": a fixed moment, for text that is kept and read again on later days (a
 * summary, an archive), where "heute" would turn wrong (pure apart from the zone).
 */
function coreui_context_moment(int $ts, ?string $tz = null): string {
  $at = (new DateTimeImmutable('@' . $ts))->setTimezone(coreui_context_zone($tz));
  return COREUI_CONTEXT_WEEKDAYS[(int)$at->format('w')] . ' ' . $at->format('d.m.Y H:i');
}

/** "heute 14:05", "gestern 21:40" or "Mo 01.12.2026 09:12" (pure apart from the zone). */
function coreui_context_stamp(int $ts, int $now, ?string $tz = null): string {
  $zone = coreui_context_zone($tz);
  $at = (new DateTimeImmutable('@' . $ts))->setTimezone($zone);
  $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone);
  $day = $at->format('Y-m-d');
  if ($day === $today->format('Y-m-d')) return 'heute ' . $at->format('H:i');
  if ($day === $today->modify('-1 day')->format('Y-m-d')) return 'gestern ' . $at->format('H:i');
  return coreui_context_moment($ts, $zone->getName());
}

/** "01.12.2026" (pure apart from the zone). */
function coreui_context_day(int $ts, ?string $tz = null): string {
  return (new DateTimeImmutable('@' . $ts))->setTimezone(coreui_context_zone($tz))->format('d.m.Y');
}

/** Short, for lists: "heute 14:05", "gestern 21:40", otherwise the day "01.12.2026" (pure apart from the zone). */
function coreui_context_when(int $ts, int $now, ?string $tz = null): string {
  $stamp = coreui_context_stamp($ts, $now, $tz);
  return str_starts_with($stamp, 'heute ') || str_starts_with($stamp, 'gestern ') ? $stamp : coreui_context_day($ts, $tz);
}

/**
 * Where the times come from: table, key column, time column and the extra columns a lookup may be
 * narrowed by. Only these; nothing from outside is put into the statement.
 */
const COREUI_CONTEXT_TIME_SOURCES = [
  'message' => ['stu_chat_messages', 'id', 'created_at', []],
  'knowledge' => ['stu_user_knowledge_sources', 'uuid', 'updated_at', []],
  'plan' => ['stu_console_project_plans', 'id', 'created_at', []],
  'project_file' => ['stu_console_project_files', 'path', 'updated_at', ['project_id']],
];

/**
 * The instants of the account's own rows ($keys) of one kind: key => UNIX timestamp. A date only adds
 * to a block of the prompt, so a failed lookup returns [] and the block stays as it was.
 */
function coreui_context_times(PDO $pdo, string $kind, int $uid, array $keys, array $scope = []): array {
  $source = COREUI_CONTEXT_TIME_SOURCES[$kind] ?? null;
  $keys = array_slice(array_values(array_unique(array_filter(array_map('strval', $keys), static fn(string $k): bool => $k !== ''))), 0, 200);
  if ($source === null || $uid <= 0 || $keys === []) return [];
  [$table, $keyCol, $timeCol, $scopeCols] = $source;
  $where = 'user_id = ?';
  $params = [$uid];
  foreach ($scopeCols as $col) {
    if (!array_key_exists($col, $scope)) return [];
    $where .= ' AND ' . $col . ' = ?';
    $params[] = (string)$scope[$col];
  }
  try {
    $st = $pdo->prepare('SELECT ' . $keyCol . ' AS k, UNIX_TIMESTAMP(' . $timeCol . ') AS ts FROM ' . $table
      . ' WHERE ' . $where . ' AND ' . $keyCol . ' IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
    $st->execute(array_merge($params, $keys));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
      $ts = coreui_context_ts($row['ts'] ?? null);
      if ($ts !== null) $out[(string)$row['k']] = $ts;
    }
    return $out;
  } catch (Throwable $e) {
    return [];
  }
}

/**
 * The span of a summary: "heute 09:12 bis 11:40", "Mo 01.12.2026 09:12 bis gestern 18:30";
 * a single moment stands alone; '' when neither end is known (pure apart from the zone).
 */
function coreui_context_period(?int $from, ?int $to, int $now, ?string $tz = null): string {
  if ($from === null && $to === null) return '';
  if ($from === null || $to === null || $from === $to) return coreui_context_stamp((int)($from ?? $to), $now, $tz);
  if ($from > $to) [$from, $to] = [$to, $from];
  $start = coreui_context_stamp($from, $now, $tz);
  $end = coreui_context_stamp($to, $now, $tz);
  // The same day reads "heute 09:12 bis 11:40", not "heute 09:12 bis heute 11:40".
  $startDay = substr($start, 0, (int)strrpos($start, ' '));
  $endDay = substr($end, 0, (int)strrpos($end, ' '));
  if ($startDay === $endDay) $end = substr($end, (int)strrpos($end, ' ') + 1);
  return $start . ' bis ' . $end;
}

/**
 * A stamp Mara copied from the conversation to the start of her answer, with the speaker
 * ("[heute 14:07] Mara (du): ") if it follows; the answer starts after it (pure).
 */
function coreui_context_strip_copied_stamp(string $reply): string {
  return (string)preg_replace(
    '~\A\s*\[(?:heute|gestern|(?:Mo|Di|Mi|Do|Fr|Sa|So) \d{2}\.\d{2}\.\d{4}) \d{2}:\d{2}\][ \t]*'
    . '(?:[^\n:\[\]]{1,60}\(du\):[ \t]*)?~u',
    '',
    $reply
  );
}
