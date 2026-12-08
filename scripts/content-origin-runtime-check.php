<?php
declare(strict_types=1);

// Run as the PHP service account, using the installed configuration and identity.
// Unlike the offline tests, this deliberately checks the real persistent mount.
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/content_origin.php';

function origin_runtime_fail(string $reason): never {
  fwrite(STDERR, 'Content origin runtime FAIL: ' . $reason . "\n");
  exit(1);
}

$python = coreui_content_origin_python();
if (str_contains($python, '/') && !is_executable($python)) {
  origin_runtime_fail('The signing Python runtime is missing or not executable. Re-run the installer/update.');
}
if (!getenv('COREUI_ORIGIN_KEY_FILE') && !getenv('COREUI_ORIGIN_CERT_FILE')) {
  $directory = coreui_content_origin_dir();
  if (!is_dir($directory) || !is_writable($directory)) {
    origin_runtime_fail('The installation identity directory is not writable by PHP. Re-run the installer/update to restore the dedicated var/content-origin mount and PHP ownership.');
  }
}

// Synthetic pixels only: no model, database, user media or published output.
$chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data
  . hex2bin(hash('crc32b', $type . $data));
$png = "\x89PNG\r\n\x1a\n"
  . $chunk('IHDR', pack('NNC5', 64, 64, 8, 2, 0, 0, 0))
  . $chunk('IDAT', gzcompress(str_repeat("\0" . str_repeat("\x32\x64\x96", 64), 64)))
  . $chunk('IEND', '');
try {
  $signed = coreui_content_origin_mark($png, '.png');
  $verified = coreui_content_origin_run($signed, '.png', 'verify');
  if (empty($verified['valid']) || ($verified['kind'] ?? '') !== 'generated') {
    origin_runtime_fail('The installed signing runtime could not verify its probe. Check the signing runtime and installation identity.');
  }
} catch (Throwable $error) {
  // Never forward parser errors, configured paths, certificate data or key contents.
  origin_runtime_fail('The installed signing runtime could not sign its probe. Check the installation identity permissions and signing runtime.');
}
echo "Content origin runtime: signing and verification with the installation identity passed.\n";
