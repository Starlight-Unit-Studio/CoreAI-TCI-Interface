<?php
declare(strict_types=1);

// Written by scripts/third-party-refresh.py from the packages' composer.json; do not edit by hand.
// Namespace prefix => directories below third_party/packages, in the order they are tried.
return [
  'Defuse\\Crypto\\' => ['defuse/php-encryption/src'],
  'Lcobucci\\JWT\\' => ['lcobucci/jwt/src'],
  'League\\Event\\' => ['league/event/src'],
  'League\\OAuth2\\Server\\' => ['league/oauth2-server/src'],
  'League\\Uri\\' => ['league/uri', 'league/uri-interfaces'],
  'Nyholm\\Psr7\\' => ['nyholm/psr7/src'],
  'Psr\\Clock\\' => ['psr/clock/src'],
  'Psr\\EventDispatcher\\' => ['psr/event-dispatcher/src'],
  'Psr\\Http\\Message\\' => ['psr/http-factory/src', 'psr/http-message/src'],
  'Psr\\Http\\Server\\' => ['psr/http-server-handler/src', 'psr/http-server-middleware/src'],
];
