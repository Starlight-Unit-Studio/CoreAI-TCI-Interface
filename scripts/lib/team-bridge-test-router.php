<?php
declare(strict_types=1);
// CoreAI 0.9.62: a router for PHP's own web server in the team bridge's acceptance test only
// (scripts/team-bridge-acceptance-selftest.php), never for a real installation.
//   php -S 127.0.0.1:<port> -t <checkout> scripts/lib/team-bridge-test-router.php
// It answers the addresses the way config/nginx.conf.template does: the sign-in's addresses go to
// api/team_bridge_oauth.php and /mcp to api/team_bridge_mcp.php, only the PHP files of nginx's own list
// run, and the pages and assets nginx serves are served. Everything else is a 404, as with nginx. The list
// of PHP files is read from the template itself; the acceptance test checks that both templates send the
// sign-in and /mcp to the same files as the two patterns below.
if (PHP_SAPI !== 'cli-server') exit(1);

const COREUI_TEST_ROUTER_OAUTH = '~^/(?:\.well-known/(?:oauth-authorization-server|oauth-protected-resource(?:/mcp)?)|oauth/(?:authorize|token))$~';
const COREUI_TEST_ROUTER_MCP = '/mcp';

$root = dirname(__DIR__, 2);
// PHP's web server runs a router without the auto_prepend_file (php-fpm behind nginx runs it before every
// script); the files the router hands on get it, so the router loads it for the two it runs itself.
$prepend = (string)ini_get('auto_prepend_file');
if ($prepend !== '' && is_file($prepend)) require_once $prepend;
$path =(string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
$notFound = static function (): bool {
  http_response_code(404);
  header('Content-Type: text/plain; charset=utf-8');
  echo "not found\n";
  return true;
};

if (preg_match('~^/(?:config|database|docs|scripts|tools|third_party|var|logs|uploads)(?:/|$)~', $path) === 1) return $notFound();
if (preg_match(COREUI_TEST_ROUTER_OAUTH, $path) === 1) {
  require $root . '/api/team_bridge_oauth.php';
  return true;
}
if ($path === COREUI_TEST_ROUTER_MCP) {
  require $root . '/api/team_bridge_mcp.php';
  return true;
}
if (preg_match('~/\.~', $path) === 1) return $notFound();
if (str_ends_with($path, '.php')) {
  $template = (string)@file_get_contents($root . '/config/nginx.conf.template');
  if (preg_match('~location \~ \^/api/\(\?:([a-z_|]+)\)\\\\\.php\$ \{~', $template, $list) !== 1) {
    http_response_code(500);
    echo "the list of PHP files was not found in config/nginx.conf.template\n";
    return true;
  }
  return preg_match('~^/api/(?:' . $list[1] . ')\.php$~', $path) === 1 ? false : $notFound();
}
if ($path === '/' || $path === '/sw.js' || $path === '/admin/index.html'
    || preg_match('~^/(?:app|connect|index|login|protocols|settings|team)\.html$~', $path) === 1
    || preg_match('~^/(?:css|js|images|assets)/.+\.(?:css|js|png|jpg|jpeg|webp|svg|woff2)$~i', $path) === 1) {
  return false;
}
return $notFound();
