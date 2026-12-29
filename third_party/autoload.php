<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.57: loads the classes of the maintained libraries in third_party/packages, and only those
 * (third_party/NOTICE.md lists them, MANIFEST.json their versions and checksums). A class is looked up
 * only below the directories third_party/autoload_map.php names for its namespace, never elsewhere; a
 * name with ".." or a null byte is never loaded. Only the code that uses a library includes this file
 * (the team bridge's OAuth authorization server and, since 0.9.58, its MCP access); nothing else in CoreAI
 * loads it. 0.9.58: the files third_party/autoload_files.php names (two small packages that define
 * functions only) are included once, after the class loader, and only from below third_party/packages.
 */

(static function (): void {
  static $registered = false;
  if ($registered) return;
  $registered = true;
  $base = __DIR__ . '/packages/';
  $map = require __DIR__ . '/autoload_map.php';
  // Longest prefix first, so a deeper namespace never falls back to a shorter one by accident.
  uksort($map, static fn(string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
  spl_autoload_register(static function (string $class) use ($base, $map): void {
    if (str_contains($class, '..') || str_contains($class, "\0") || str_contains($class, '/')) return;
    foreach ($map as $prefix => $dirs) {
      if (!str_starts_with($class, $prefix)) continue;
      $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
      foreach ($dirs as $dir) {
        $file = $base . $dir . '/' . $relative;
        if (is_file($file)) {
          require_once $file;
          return;
        }
      }
      return;
    }
  }, true, false);
  foreach (require __DIR__ . '/autoload_files.php' as $relative) {
    if (!is_string($relative) || str_contains($relative, '..') || str_contains($relative, "\0") || !str_ends_with($relative, '.php')) continue;
    if (is_file($base . $relative)) require_once $base . $relative;
  }
})();
