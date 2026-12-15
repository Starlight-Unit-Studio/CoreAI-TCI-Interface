<?php
declare(strict_types=1);
// CoreAI 0.9.9 (#453): every self-test that deletes an account (even one rolled back) writes the restore
// ledger. Include this before the first deletion: the ledger then lives in a temporary folder that is removed
// at the end, never in the installation's var/account-erasure. scripts/account-erasure-ledger-selftest.php
// checks that every such test includes it.
if (!defined('COREUI_ERASURE_LEDGER_DIR')) {
  $coreuiLedgerTestDir = sys_get_temp_dir() . '/coreai-ledger-test-' . bin2hex(random_bytes(8));
  if (!mkdir($coreuiLedgerTestDir, 0700)) {
    fwrite(STDERR, "Restore ledger test folder could not be created\n");
    exit(1);
  }
  define('COREUI_ERASURE_LEDGER_DIR', $coreuiLedgerTestDir);
  // No backup list: every entry stays while the test runs.
  define('COREUI_ERASURE_LEDGER_BACKUPS', $coreuiLedgerTestDir . '/no-backups.json');
  register_shutdown_function(static function () use ($coreuiLedgerTestDir): void {
    foreach (glob($coreuiLedgerTestDir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
      if (basename($file) !== '.' && basename($file) !== '..' && (is_file($file) || is_link($file))) @unlink($file);
    }
    @rmdir($coreuiLedgerTestDir);
  });
}
