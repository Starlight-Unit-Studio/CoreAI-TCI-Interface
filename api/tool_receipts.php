<?php
declare(strict_types=1);

function coreui_tool_exit_code(mixed $value): ?int {
  if (is_string($value)) {
    $value=trim($value);
    if (preg_match('~^-?[0-9]{1,10}$~D',$value)!==1) return null;
  } elseif (!is_int($value)) return null;
  $valid=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>-2147483648,'max_range'=>2147483647]]);
  return $valid===false ? null : $valid;
}

/** A finished process without an actual exit code is not a successful execution. */
function coreui_tool_process_receipt(array $run): array {
  $status=$run['status'] ?? '';
  if ($status==='queued' || $status==='running') return ['state'=>'info','proof'=>[],'reason'=>'process_pending'];
  $exit=coreui_tool_exit_code($run['exit_code'] ?? null);
  if ($status!=='done' || $exit===null) return ['state'=>'error','proof'=>[],
    'reason'=>$status==='done' ? 'process_exit_unknown' : 'process_result_missing'];
  return ['state'=>$exit===0 ? 'success' : 'error','proof'=>['exit_code'=>$exit],'reason'=>'process_result'];
}

/** Private request-local typed evidence, produced by authorized executors, never by model prose. */
function coreui_tool_receipt_key(array $tool): string {
  return hash('sha256', (string)($tool['tool'] ?? '') . "\n" . (string)($tool['input'] ?? ''));
}
function coreui_tool_receipt_begin(array $tool): void {
  $GLOBALS['COREUI_TOOL_RECEIPT'] = ['key'=>coreui_tool_receipt_key($tool),'receipt'=>null];
}
function coreui_tool_receipt_set(string $state, array $proof, string $reason = 'verified_tool_result'): void {
  if (!in_array($state, ['success','error','info'], true) || !isset($GLOBALS['COREUI_TOOL_RECEIPT']['key'])) return;
  $safe = [];
  foreach (['exit_code','http_code'] as $key) if (isset($proof[$key]) && is_int($proof[$key])) $safe[$key] = $proof[$key];
  $GLOBALS['COREUI_TOOL_RECEIPT']['receipt'] = ['state'=>$state,'proof'=>$safe,
    'reason'=>preg_match('~^[a-z0-9_]{1,64}$~D', $reason) === 1 ? $reason : 'tool_result_unknown'];
}
function coreui_tool_receipt_get(array $tool): ?array {
  $entry = $GLOBALS['COREUI_TOOL_RECEIPT'] ?? null;
  return is_array($entry) && ($entry['key'] ?? '') === coreui_tool_receipt_key($tool)
    && is_array($entry['receipt'] ?? null) ? $entry['receipt'] : null;
}
