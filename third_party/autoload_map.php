<?php
declare(strict_types=1);

// Written by scripts/third-party-refresh.py from the packages' composer.json; do not edit by hand.
// Namespace prefix => directories below third_party/packages, in the order they are tried.
return [
  'Defuse\\Crypto\\' => ['defuse/php-encryption/src'],
  'Doctrine\\Deprecations\\' => ['doctrine/deprecations/src'],
  'Http\\Discovery\\' => ['php-http/discovery/src'],
  'Lcobucci\\JWT\\' => ['lcobucci/jwt/src'],
  'League\\Event\\' => ['league/event/src'],
  'League\\OAuth2\\Server\\' => ['league/oauth2-server/src'],
  'League\\Uri\\' => ['league/uri', 'league/uri-interfaces'],
  'Mcp\\' => ['mcp/sdk/src'],
  'Nyholm\\Psr7\\' => ['nyholm/psr7/src'],
  'Opis\\JsonSchema\\' => ['opis/json-schema/src'],
  'Opis\\String\\' => ['opis/string/src'],
  'Opis\\Uri\\' => ['opis/uri/src'],
  'PHPStan\\PhpDocParser\\' => ['phpstan/phpdoc-parser/src'],
  'Psr\\Clock\\' => ['psr/clock/src'],
  'Psr\\Container\\' => ['psr/container/src'],
  'Psr\\EventDispatcher\\' => ['psr/event-dispatcher/src'],
  'Psr\\Http\\Client\\' => ['psr/http-client/src'],
  'Psr\\Http\\Message\\' => ['psr/http-factory/src', 'psr/http-message/src'],
  'Psr\\Http\\Server\\' => ['psr/http-server-handler/src', 'psr/http-server-middleware/src'],
  'Psr\\Log\\' => ['psr/log/src'],
  'Symfony\\Component\\Uid\\' => ['symfony/uid'],
  'Symfony\\Polyfill\\Uuid\\' => ['symfony/polyfill-uuid'],
  'Webmozart\\Assert\\' => ['webmozart/assert/src'],
  'phpDocumentor\\Reflection\\' => ['phpdocumentor/reflection-common/src', 'phpdocumentor/reflection-docblock/src', 'phpdocumentor/type-resolver/src'],
];
