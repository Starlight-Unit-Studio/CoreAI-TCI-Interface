<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.57: the team bridge's OAuth 2.1 authorization server, on the maintained OAuth library
 * league/oauth2-server (third_party/, unchanged; third_party/NOTICE.md).
 *
 * The library checks the authorization request, issues and encrypts the authorization code, checks it
 * and the PKCE verifier at the token endpoint, and rotates refresh tokens. CoreAI adds what the library
 * does not do, around it and never by changing it:
 *  - PKCE with S256 only (the library would also take "plain"): refused before the library sees it.
 *  - The resource (RFC 8707): every request names the MCP access of this installation, and every token
 *    is bound to it; anything else is invalid_target.
 *  - The issuer in every answer to the browser (RFC 9207): "iss" is added to each redirect, success or
 *    error, exactly as the metadata names it.
 *  - The client: only one the Inhaber lets in, read from its own Client ID Metadata Document, with the
 *    callbacks both name; a client that can sign proves itself with a signed assertion (private_key_jwt,
 *    RS256, its keys from its own origin, each assertion once); nobody uses a shared secret.
 *  - The access token is not the library's signed token but a key of the bridge with the audience
 *    'mcp' (api/team_bridge_tokens.php): opaque, stored only as a checksum, revocable at once, and every
 *    key check applies to it. The key pair the library's constructor asks for is therefore only a
 *    placeholder made in memory; nothing is ever signed with it.
 *  - An authorization code or refresh token that comes a second time ends the whole connection.
 * Who a connection speaks for is decided by the owner's connection code (api/team_bridge_oauth_store.php),
 * never by the client.
 */

require_once __DIR__ . '/team_bridge_oauth_store.php';
require_once __DIR__ . '/team_bridge_api.php';  // the JSON helpers of the bridge's HTTP side
require_once __DIR__ . '/abuse_guard.php';      // counters for wrong codes and used assertions
require_once dirname(__DIR__) . '/third_party/autoload.php';

use Defuse\Crypto\Key;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256 as Rs256;
use Lcobucci\JWT\Token\Parser as JwtParser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\RelatedTo;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator as JwtValidator;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Entities\Traits\AuthCodeTrait;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\RefreshTokenTrait;
use League\OAuth2\Server\Entities\Traits\ScopeTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Clock\ClockInterface;

// The leeway for the clocks of client and server, and the longest a client assertion may be valid.
const COREUI_TEAM_BRIDGE_OAUTH_CLOCK_LEEWAY = 30;
const COREUI_TEAM_BRIDGE_OAUTH_ASSERTION_MAX_SECONDS = 3600;
// Failed token requests per network before the token endpoint answers 429 for a while.
const COREUI_TEAM_BRIDGE_OAUTH_TOKEN_FAILS = 30;

/** What one request knows: the database, the addresses, the fetcher and the client checked for it. */
final class CoreuiTbOauthContext {
  public ?array $client = null;       // the checked client of this request
  public ?array $reuse = null;        // a connection whose code or refresh token came a second time
  public ?array $grant = null;        // the connection a token request worked on, for the log
  public function __construct(public readonly PDO $pdo, public readonly array $urls, public readonly mixed $fetch) {}
}

final class CoreuiTbOauthClient implements ClientEntityInterface {
  use EntityTrait, ClientTrait;
  public function __construct(array $doc) {
    $this->setIdentifier($doc['client_id']);
    $this->name = $doc['client_name'];
    $this->redirectUri = $doc['redirect_uris'];
    // Never confidential to the library: CoreAI has authenticated the client before the library runs.
    $this->isConfidential = false;
  }
  public function supportsGrantType(string $grantType): bool {
    return in_array($grantType, ['authorization_code', 'refresh_token'], true);
  }
}

final class CoreuiTbOauthScope implements ScopeEntityInterface {
  use EntityTrait, ScopeTrait;
  public function __construct(string $id) { $this->setIdentifier($id); }
}

final class CoreuiTbOauthUser implements UserEntityInterface {
  use EntityTrait;
  public function __construct(string $subject) { $this->setIdentifier($subject); }
}

final class CoreuiTbOauthAuthCode implements AuthCodeEntityInterface {
  use EntityTrait, TokenEntityTrait, AuthCodeTrait;
}

final class CoreuiTbOauthRefreshToken implements RefreshTokenEntityInterface {
  use EntityTrait, RefreshTokenTrait;
}

final class CoreuiTbOauthAccessToken implements AccessTokenEntityInterface {
  use EntityTrait, TokenEntityTrait;
  public ?string $raw = null; // the bridge key, set when the token is stored
  public function setPrivateKey(CryptKeyInterface $privateKey): void {
    // Nothing is signed: the access token is a key of the bridge.
  }
  public function toString(): string {
    if ($this->raw === null) throw new LogicException('access_token_not_stored');
    return $this->raw;
  }
}

/** The token answer with the scopes that were granted (RFC 6749, 5.1: they may be fewer than asked for). */
final class CoreuiTbOauthTokenResponse extends BearerTokenResponse {
  protected function getExtraParams(AccessTokenEntityInterface $accessToken): array {
    return ['scope' => implode(' ', array_map(static fn(ScopeEntityInterface $s): string => $s->getIdentifier(), $accessToken->getScopes()))];
  }
}

final class CoreuiTbOauthClients implements ClientRepositoryInterface {
  public function __construct(private readonly CoreuiTbOauthContext $ctx) {}
  public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface {
    $doc = $this->ctx->client;
    return $doc !== null && hash_equals($doc['client_id'], $clientIdentifier) ? new CoreuiTbOauthClient($doc) : null;
  }
  public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool {
    return false; // never asked (no client is confidential to the library); fails closed if it ever were
  }
}

final class CoreuiTbOauthScopes implements ScopeRepositoryInterface {
  public function __construct(private readonly CoreuiTbOauthContext $ctx) {}
  public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface {
    return isset(COREUI_TEAM_BRIDGE_OAUTH_SCOPES[$identifier]) || $identifier === COREUI_TEAM_BRIDGE_OAUTH_OFFLINE ? new CoreuiTbOauthScope($identifier) : null;
  }
  public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, string|null $userIdentifier = null,
                                 ?string $authCodeId = null): array {
    $grant = $userIdentifier === null ? null : coreui_team_bridge_oauth_grant_live($this->ctx->pdo, $userIdentifier);
    if ($grant === null || !hash_equals($grant['client_id'], $clientEntity->getIdentifier())) {
      throw OAuthServerException::invalidGrant('the connection has ended');
    }
    $granted = coreui_team_bridge_oauth_scope_grant(array_map(static fn(ScopeEntityInterface $s): string => $s->getIdentifier(), $scopes), $grant['scopes']);
    if ($granted === null) throw OAuthServerException::invalidScope(implode(' ', array_map(static fn($s) => $s->getIdentifier(), $scopes)));
    return array_map(static fn(string $id): ScopeEntityInterface => new CoreuiTbOauthScope($id), $granted['oauth']);
  }
}

/** The checksum under which an identifier the library gave is stored. */
function coreui_team_bridge_oauth_ref(string $identifier): string {
  return hash('sha256', 'coreai-team-bridge-oauth|' . $identifier);
}

/**
 * Claims a code or refresh token for this request (once: used_at): true when it may be used. A second use
 * is noted in the context, so the handler ends the whole connection once the request's transaction is
 * rolled back. A code or token of an ended connection, or of another client, is never usable.
 */
function coreui_team_bridge_oauth_claim(CoreuiTbOauthContext $ctx, string $identifier, string $kind): bool {
  $pdo = $ctx->pdo;
  $ref = coreui_team_bridge_oauth_ref($identifier);
  $row = coreui_team_bridge_row($pdo, 'SELECT o.id, o.user_id, o.grant_id, o.used_at, o.revoked_at, o.expires_at > NOW(3) AS live, g.subject, g.agent_id '
    . 'FROM stu_team_bridge_oauth_tokens o JOIN stu_team_bridge_oauth_grants g ON g.id = o.grant_id AND g.user_id = o.user_id '
    . 'WHERE o.ref_sha256 = ? AND o.kind = ? FOR UPDATE', [$ref, $kind]);
  if ($row === null) return false;
  $ctx->grant = ['user_id' => (int)$row['user_id'], 'agent_id' => (int)$row['agent_id'], 'grant_id' => (int)$row['grant_id']];
  if ($row['used_at'] !== null) {
    $ctx->reuse = $ctx->grant;
    return false;
  }
  if ($row['revoked_at'] !== null || (int)$row['live'] !== 1) return false;
  $grant = coreui_team_bridge_oauth_grant_live($pdo, (string)$row['subject'], true);
  if ($grant === null || $ctx->client === null || !hash_equals($grant['client_id'], $ctx->client['client_id'])) return false;
  $pdo->prepare('UPDATE stu_team_bridge_oauth_tokens SET used_at = NOW(3) WHERE id = ? AND used_at IS NULL')->execute([(int)$row['id']]);
  return true;
}

/** The live connection behind a token's subject, or the library's invalid_grant. */
function coreui_team_bridge_oauth_grant_or_fail(CoreuiTbOauthContext $ctx, ?string $subject): array {
  $grant = $subject === null ? null : coreui_team_bridge_oauth_grant_live($ctx->pdo, $subject);
  if ($grant === null) throw OAuthServerException::invalidGrant('the connection has ended');
  return $grant;
}

/** The end of something issued for $grant: $seconds from now, never after the connection ends (database clock). */
function coreui_team_bridge_oauth_until(PDO $pdo, array $grant, int $seconds): array {
  $end = 'LEAST(NOW(3) + INTERVAL ' . $seconds . ' SECOND, CAST(? AS DATETIME(3)))';
  $row = coreui_team_bridge_row($pdo, "SELECT {$end} AS until_at, TIMESTAMPDIFF(SECOND, NOW(3), {$end}) AS secs", [$grant['expires_at'], $grant['expires_at']]);
  return [(string)$row['until_at'], max(1, (int)$row['secs'])];
}

function coreui_team_bridge_oauth_store_ref(PDO $pdo, array $grant, string $kind, string $identifier, string $until, ?int $keyId = null): void {
  $pdo->prepare('INSERT INTO stu_team_bridge_oauth_tokens (user_id, grant_id, kind, ref_sha256, key_id, created_at, expires_at) VALUES (?, ?, ?, ?, ?, NOW(3), ?)')
    ->execute([$grant['user_id'], $grant['grant_id'], $kind, coreui_team_bridge_oauth_ref($identifier), $keyId, $until]);
}

final class CoreuiTbOauthAuthCodes implements AuthCodeRepositoryInterface {
  public function __construct(private readonly CoreuiTbOauthContext $ctx) {}
  public function getNewAuthCode(): AuthCodeEntityInterface { return new CoreuiTbOauthAuthCode(); }
  public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void {
    $grant = coreui_team_bridge_oauth_grant_or_fail($this->ctx, $authCodeEntity->getUserIdentifier());
    [$until] = coreui_team_bridge_oauth_until($this->ctx->pdo, $grant, COREUI_TEAM_BRIDGE_OAUTH_CODE_SECONDS);
    coreui_team_bridge_oauth_store_ref($this->ctx->pdo, $grant, 'code', $authCodeEntity->getIdentifier(), $until);
  }
  public function revokeAuthCode(string $codeId): void {
    $this->ctx->pdo->prepare("UPDATE stu_team_bridge_oauth_tokens SET used_at = COALESCE(used_at, NOW(3)) WHERE ref_sha256 = ? AND kind = 'code'")
      ->execute([coreui_team_bridge_oauth_ref($codeId)]);
  }
  public function isAuthCodeRevoked(string $codeId): bool {
    return !coreui_team_bridge_oauth_claim($this->ctx, $codeId, 'code');
  }
}

final class CoreuiTbOauthRefreshTokens implements RefreshTokenRepositoryInterface {
  public function __construct(private readonly CoreuiTbOauthContext $ctx) {}
  public function getNewRefreshToken(): ?RefreshTokenEntityInterface { return new CoreuiTbOauthRefreshToken(); }
  public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void {
    $grant = coreui_team_bridge_oauth_grant_or_fail($this->ctx, $refreshTokenEntity->getAccessToken()->getUserIdentifier());
    // A refresh token lasts as long as its connection, never longer.
    [$until, $secs] = coreui_team_bridge_oauth_until($this->ctx->pdo, $grant, COREUI_TEAM_BRIDGE_OAUTH_GRANT_DAY_BOUNDS[1] * 86400);
    $refreshTokenEntity->setExpiryDateTime(new DateTimeImmutable('@' . (time() + $secs)));
    coreui_team_bridge_oauth_store_ref($this->ctx->pdo, $grant, 'refresh', $refreshTokenEntity->getIdentifier(), $until);
  }
  public function revokeRefreshToken(string $tokenId): void {
    $this->ctx->pdo->prepare("UPDATE stu_team_bridge_oauth_tokens SET revoked_at = COALESCE(revoked_at, NOW(3)) WHERE ref_sha256 = ? AND kind = 'refresh'")
      ->execute([coreui_team_bridge_oauth_ref($tokenId)]);
  }
  public function isRefreshTokenRevoked(string $tokenId): bool {
    return !coreui_team_bridge_oauth_claim($this->ctx, $tokenId, 'refresh');
  }
}

final class CoreuiTbOauthAccessTokens implements AccessTokenRepositoryInterface {
  public function __construct(private readonly CoreuiTbOauthContext $ctx) {}
  public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, string|null $userIdentifier = null): AccessTokenEntityInterface {
    $token = new CoreuiTbOauthAccessToken();
    $token->setClient($clientEntity);
    foreach ($scopes as $scope) $token->addScope($scope);
    if ($userIdentifier !== null) $token->setUserIdentifier($userIdentifier);
    return $token;
  }
  /**
   * Stores the access token as a key of the bridge (audience 'mcp') for the connection's participant,
   * with the connection's scopes that were granted, for one hour and never past the connection's end.
   * Keys of the connection that ended more than a day ago are removed on the way, so the table stays small.
   */
  public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void {
    $pdo = $this->ctx->pdo;
    $grant = coreui_team_bridge_oauth_grant_or_fail($this->ctx, $accessTokenEntity->getUserIdentifier());
    $bridge = [];
    foreach ($accessTokenEntity->getScopes() as $scope) {
      $mapped = COREUI_TEAM_BRIDGE_OAUTH_SCOPES[$scope->getIdentifier()] ?? null;
      if ($mapped !== null && in_array($mapped, $grant['scopes'], true)) $bridge[] = $mapped;
    }
    $bridge = array_values(array_filter(COREUI_TEAM_BRIDGE_TOKEN_SCOPES, static fn(string $s): bool => in_array($s, $bridge, true)));
    if ($bridge === []) throw OAuthServerException::invalidScope('');
    $pdo->prepare('DELETE t FROM stu_team_bridge_tokens t JOIN stu_team_bridge_oauth_tokens o ON o.key_id = t.id '
      . 'WHERE o.grant_id = ? AND o.user_id = ? AND t.expires_at < NOW(3) - INTERVAL 1 DAY')->execute([$grant['grant_id'], $grant['user_id']]);
    $pdo->prepare("DELETE FROM stu_team_bridge_oauth_tokens WHERE grant_id = ? AND user_id = ? AND kind IN ('code', 'refresh') AND expires_at < NOW(3) - INTERVAL 1 DAY")
      ->execute([$grant['grant_id'], $grant['user_id']]);
    [$until, $secs] = coreui_team_bridge_oauth_until($pdo, $grant, COREUI_TEAM_BRIDGE_OAUTH_ACCESS_SECONDS);
    $raw = coreui_team_bridge_token_new();
    $pdo->prepare("INSERT INTO stu_team_bridge_tokens (user_id, agent_id, token_sha256, hint, audience, scopes, created_at, expires_at) VALUES (?, ?, ?, ?, 'mcp', ?, NOW(3), ?)")
      ->execute([$grant['user_id'], $grant['agent_id'], coreui_team_bridge_token_hash($raw), coreui_team_bridge_token_hint($raw), implode(',', $bridge), $until]);
    $keyId = (int)$pdo->lastInsertId();
    coreui_team_bridge_oauth_store_ref($pdo, $grant, 'access', $accessTokenEntity->getIdentifier(), $until, $keyId);
    $pdo->prepare('UPDATE stu_team_bridge_oauth_grants SET last_used_at = NOW(3) WHERE id = ? AND user_id = ?')->execute([$grant['grant_id'], $grant['user_id']]);
    $accessTokenEntity->setExpiryDateTime(new DateTimeImmutable('@' . (time() + $secs)));
    if ($accessTokenEntity instanceof CoreuiTbOauthAccessToken) $accessTokenEntity->raw = $raw;
    $this->ctx->grant = ['user_id' => $grant['user_id'], 'agent_id' => $grant['agent_id'], 'grant_id' => $grant['grant_id']];
  }
  public function revokeAccessToken(string $tokenId): void {
    $ref = coreui_team_bridge_oauth_ref($tokenId);
    $this->ctx->pdo->prepare("UPDATE stu_team_bridge_tokens t JOIN stu_team_bridge_oauth_tokens o ON o.key_id = t.id SET t.revoked_at = NOW(3), t.revoked_reason = 'revoked' "
      . "WHERE o.ref_sha256 = ? AND o.kind = 'access' AND t.revoked_at IS NULL")->execute([$ref]);
    $this->ctx->pdo->prepare("UPDATE stu_team_bridge_oauth_tokens SET revoked_at = COALESCE(revoked_at, NOW(3)) WHERE ref_sha256 = ? AND kind = 'access'")->execute([$ref]);
  }
  public function isAccessTokenRevoked(string $tokenId): bool {
    // Not asked by CoreAI's own checks (a key is checked by api/team_bridge_tokens.php); fails closed.
    $row = coreui_team_bridge_row($this->ctx->pdo, "SELECT o.revoked_at, o.expires_at > NOW(3) AS live, g.subject FROM stu_team_bridge_oauth_tokens o "
      . "JOIN stu_team_bridge_oauth_grants g ON g.id = o.grant_id AND g.user_id = o.user_id WHERE o.ref_sha256 = ? AND o.kind = 'access'",
      [coreui_team_bridge_oauth_ref($tokenId)]);
    return $row === null || $row['revoked_at'] !== null || (int)$row['live'] !== 1 || coreui_team_bridge_oauth_grant_live($this->ctx->pdo, (string)$row['subject']) === null;
  }
}

/**
 * The key pair the library's constructor requires for signed access tokens, which CoreAI does not issue: an
 * EC key made in memory for this process, never stored and never used to sign anything.
 */
function coreui_team_bridge_oauth_placeholder_key(): CryptKey {
  static $pem = null;
  if ($pem === null) {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if ($key === false || !openssl_pkey_export($key, $out) || !is_string($out)) throw new RuntimeException('team_bridge_oauth_placeholder_key');
    $pem = $out;
  }
  return new CryptKey($pem, null, false);
}

/** The library's server for one request, with CoreAI's repositories and the installation's sealing key. */
function coreui_team_bridge_oauth_server(CoreuiTbOauthContext $ctx): AuthorizationServer {
  $secret = coreui_team_bridge_oauth_secret($ctx->pdo, static fn(): string => Key::createNewRandomKey()->saveToAsciiSafeString());
  $server = new AuthorizationServer(new CoreuiTbOauthClients($ctx), new CoreuiTbOauthAccessTokens($ctx), new CoreuiTbOauthScopes($ctx),
    coreui_team_bridge_oauth_placeholder_key(), Key::loadFromAsciiSafeString($secret), new CoreuiTbOauthTokenResponse());
  $server->revokeRefreshTokens(true);
  $week = new DateInterval('P' . COREUI_TEAM_BRIDGE_OAUTH_GRANT_DAY_BOUNDS[1] . 'D');
  $access = new DateInterval('PT' . COREUI_TEAM_BRIDGE_OAUTH_ACCESS_SECONDS . 'S');
  $code = new AuthCodeGrant(new CoreuiTbOauthAuthCodes($ctx), new CoreuiTbOauthRefreshTokens($ctx), new DateInterval('PT' . COREUI_TEAM_BRIDGE_OAUTH_CODE_SECONDS . 'S'));
  $code->setRefreshTokenTTL($week);
  $server->enableGrantType($code, $access);
  $refresh = new RefreshTokenGrant(new CoreuiTbOauthRefreshTokens($ctx));
  $refresh->setRefreshTokenTTL($week);
  $server->enableGrantType($refresh, $access);
  return $server;
}

// --- The client's signed assertion (private_key_jwt, RFC 7523) -----------------------------------------------

/** The base64url text of a big number without its sign byte. */
function coreui_team_bridge_oauth_b64url_decode(mixed $value): ?string {
  if (!is_string($value) || $value === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) return null;
  $raw = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
  return is_string($raw) ? $raw : null;
}

function coreui_team_bridge_oauth_der(int $tag, string $content): string {
  $len = strlen($content);
  if ($len < 0x80) return chr($tag) . chr($len) . $content;
  $bytes = ltrim(pack('N', $len), "\0");
  return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
}

/**
 * A public RSA signing key of the client's key set (JWK) as PEM: kty RSA, for signing (use "sig" or not
 * stated), RS256 (or not stated), at least 2048 bits, a sane exponent. Null otherwise.
 */
function coreui_team_bridge_oauth_jwk_pem(mixed $jwk): ?string {
  if (!is_array($jwk) || ($jwk['kty'] ?? null) !== 'RSA') return null;
  if (isset($jwk['use']) && $jwk['use'] !== 'sig') return null;
  if (isset($jwk['alg']) && $jwk['alg'] !== 'RS256') return null;
  if (isset($jwk['d']) || isset($jwk['p'])) return null; // a private key never belongs in a public key set
  $n = coreui_team_bridge_oauth_b64url_decode($jwk['n'] ?? null);
  $e = coreui_team_bridge_oauth_b64url_decode($jwk['e'] ?? null);
  if ($n === null || $e === null) return null;
  $n = ltrim($n, "\0");
  $e = ltrim($e, "\0");
  if (strlen($n) < 256 || strlen($n) > 1024 || $e === '' || strlen($e) > 4) return null;
  $int = static fn(string $bytes): string => coreui_team_bridge_oauth_der(0x02, (ord($bytes[0]) & 0x80 ? "\0" : '') . $bytes);
  $rsa = coreui_team_bridge_oauth_der(0x30, $int($n) . $int($e));
  $algo = coreui_team_bridge_oauth_der(0x30, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
  $spki = coreui_team_bridge_oauth_der(0x30, $algo . coreui_team_bridge_oauth_der(0x03, "\0" . $rsa));
  $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
  $key = openssl_pkey_get_public($pem);
  $details = $key === false ? false : openssl_pkey_get_details($key);
  return is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA && (int)($details['bits'] ?? 0) >= 2048 ? $pem : null;
}

/** A clock for the JWT checks; the self-test sets its own time. */
function coreui_team_bridge_oauth_clock(?int $now = null): ClockInterface {
  return new class ($now) implements ClockInterface {
    public function __construct(private readonly ?int $at) {}
    public function now(): DateTimeImmutable { return new DateTimeImmutable($this->at === null ? 'now' : '@' . $this->at); }
  };
}

/**
 * Checks a client assertion: a JWT signed with RS256 by a key of the client's own key set (jwks_uri, by
 * kid), issued by and about the client (iss = sub = client_id), meant for this server (aud: the token
 * endpoint or the issuer), valid now with an expiry at most an hour ahead, and with a jti never seen
 * before (remembered until it expires). Throws invalid_client.
 */
function coreui_team_bridge_oauth_assertion_check(CoreuiTbOauthContext $ctx, array $client, string $jwt, ?int $now = null): void {
  $now = $now ?? time();
  $bad = static fn(string $hint): never => coreui_team_bridge_oauth_fail('invalid_client', $hint, 401);
  if (strlen($jwt) > 8192) $bad('the client assertion is too long');
  try {
    $token = (new JwtParser(new JoseEncoder()))->parse($jwt);
  } catch (Throwable) {
    $bad('the client assertion cannot be read');
  }
  if (!$token instanceof UnencryptedToken) $bad('the client assertion cannot be read');
  $headers = $token->headers();
  if ($headers->get('alg') !== 'RS256') $bad('the client assertion must be signed with RS256');
  $kid = $headers->get('kid');
  $set = $client['jwks_uri'] === null ? null : coreui_team_bridge_oauth_fetch_json($client['jwks_uri'], $ctx->fetch);
  $keys = is_array($set['keys'] ?? null) && array_is_list($set['keys']) ? $set['keys'] : [];
  $candidates = array_values(array_filter($keys, static fn($k): bool => is_array($k) && ($kid === null ? true : ($k['kid'] ?? null) === $kid)));
  if ($kid === null && count($candidates) !== 1) $bad('the client assertion names no key');
  $pem = $candidates === [] ? null : coreui_team_bridge_oauth_jwk_pem($candidates[0]);
  if ($pem === null) $bad('the signing key of the client assertion is unknown');
  $claims = $token->claims();
  $id = $client['client_id'];
  try {
    (new JwtValidator())->assert($token, new SignedWith(new Rs256(), InMemory::plainText($pem)), new IssuedBy($id), new RelatedTo($id),
      new LooseValidAt(coreui_team_bridge_oauth_clock($now), new DateInterval('PT' . COREUI_TEAM_BRIDGE_OAUTH_CLOCK_LEEWAY . 'S')));
  } catch (Throwable) {
    $bad('the client assertion does not hold');
  }
  $aud = $claims->get('aud');
  $aud = is_array($aud) ? $aud : [$aud];
  if (array_intersect($aud, [$ctx->urls['token'], $ctx->urls['issuer']]) === []) $bad('the client assertion is meant for another server');
  $exp = $claims->get('exp');
  if (!$exp instanceof DateTimeImmutable || $exp->getTimestamp() > $now + COREUI_TEAM_BRIDGE_OAUTH_ASSERTION_MAX_SECONDS + COREUI_TEAM_BRIDGE_OAUTH_CLOCK_LEEWAY) {
    $bad('the client assertion must expire within an hour');
  }
  $jti = $claims->get('jti');
  if (!is_string($jti) || $jti === '' || strlen($jti) > 256) $bad('the client assertion has no jti');
  $window = max(60, $exp->getTimestamp() - $now + COREUI_TEAM_BRIDGE_OAUTH_CLOCK_LEEWAY);
  $seen = coreui_abuse_count($ctx->pdo, coreui_abuse_key($ctx->pdo, 'team_bridge_oauth_jti', $id . '|' . $jti), $window, 1, $now);
  if ($seen['n'] > 1) $bad('the client assertion was used before');
}

// --- The requests ----------------------------------------------------------------------------------------------

/** An answer: status, headers and body. */
function coreui_team_bridge_oauth_answer(int $status, array $body, array $headers = []): array {
  return ['status' => $status, 'headers' => ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache'] + $headers,
    'body' => coreui_team_bridge_http_json($body)];
}

function coreui_team_bridge_oauth_error_answer(CoreuiTeamBridgeOauthError $e): array {
  $headers = $e->status === 401 ? ['WWW-Authenticate' => 'Bearer error="' . $e->error . '"'] : [];
  return coreui_team_bridge_oauth_answer($e->status, ['error' => $e->error, 'error_description' => $e->hint], $headers);
}

/** A redirect of the browser; to the client it always carries CoreAI's issuer (RFC 9207). */
function coreui_team_bridge_oauth_redirect(string $location): array {
  return ['status' => 302, 'headers' => ['Location' => $location, 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'], 'body' => ''];
}

function coreui_team_bridge_oauth_with_iss(string $location, string $issuer): string {
  return $location . (str_contains($location, '?') ? '&' : '?') . 'iss=' . rawurlencode($issuer);
}

/** The connect page with an error the browser can show (nothing to send back to a client). */
function coreui_team_bridge_oauth_page_error(array $urls, string $code): array {
  return coreui_team_bridge_oauth_redirect($urls['connect'] . '#error=' . rawurlencode($code));
}

/** The library's view of an authorization request with these (already checked) parameters. */
function coreui_team_bridge_oauth_psr_authorize(array $urls, array $params): ServerRequest {
  return (new ServerRequest('GET', $urls['authorize'] . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986)))->withQueryParams($params);
}

/** The parameters of an authorization request that CoreAI keeps for the connect page. */
const COREUI_TEAM_BRIDGE_OAUTH_AUTHORIZE_KEEP = ['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'resource'];

/**
 * Checks an authorization request up to where its client and callback are known. Returns [client, the
 * parameters to keep, null, why] or [client|null, params, an answer, why] when it must stop: to the connect
 * page while the callback is not known to be the client's, to the client (with iss) once it is. 0.9.62: why
 * is [result, detail] for the owner's list of sign-in attempts (api/team_bridge_oauth_store.php).
 */
function coreui_team_bridge_oauth_authorize_check(CoreuiTbOauthContext $ctx, array $params): array {
  $urls = $ctx->urls;
  $clientId = $params['client_id'] ?? '';
  try {
    $client = coreui_team_bridge_oauth_client($ctx->pdo, $clientId, $ctx->fetch);
  } catch (CoreuiTeamBridgeOauthError $e) {
    $why = match (true) {
      $e->hint === 'this client is not let in' => ['client_not_listed', null],
      $e->hint === 'no callback is both let in and in the document' => ['no_common_callback', null],
      default => ['document_refused', COREUI_TEAM_BRIDGE_OAUTH_DOCUMENT_PROBLEMS[$e->hint] ?? null],
    };
    return [null, $params, coreui_team_bridge_oauth_page_error($urls, 'unknown_client'), $why];
  }
  $redirect = $params['redirect_uri'] ?? '';
  if (!in_array($redirect, $client['redirect_uris'], true)) {
    return [$client, $params, coreui_team_bridge_oauth_page_error($urls, 'unknown_callback'), ['callback_not_accepted', null]];
  }
  $back = static fn(string $error, string $hint): array => [$client, $params, coreui_team_bridge_oauth_redirect(coreui_team_bridge_oauth_with_iss(
    coreui_team_bridge_oauth_redirect_url($redirect, ['error' => $error, 'error_description' => $hint, 'state' => $params['state'] ?? null]), $urls['issuer'])),
    [$error, $hint]];
  $state = $params['state'] ?? null;
  if ($state !== null && (strlen($state) > 2048 || preg_match('/^[\x20-\x7E]*$/D', $state) !== 1)) return $back('invalid_request', 'state is too long or not printable');
  if (($params['response_type'] ?? '') !== 'code') return $back('unsupported_response_type', 'only the authorization code flow');
  if (($params['code_challenge_method'] ?? '') !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43}$/D', (string)($params['code_challenge'] ?? '')) !== 1) {
    return $back('invalid_request', 'PKCE with S256 is required');
  }
  if (($params['resource'] ?? '') !== $urls['resource']) return $back('invalid_target', 'the resource must be ' . $urls['resource']);
  try {
    coreui_team_bridge_oauth_scope_list($params['scope'] ?? null);
  } catch (CoreuiTeamBridgeOauthError $e) {
    return $back($e->error, $e->hint);
  }
  $settings = coreui_team_bridge_settings($ctx->pdo);
  if ($settings['accounts'] === [] || !$settings['external']) return $back('access_denied', 'the access from outside is not released');
  if ($settings['paused']) return $back('temporarily_unavailable', 'the team bridge is paused');
  $keep = [];
  foreach (COREUI_TEAM_BRIDGE_OAUTH_AUTHORIZE_KEEP as $key) if (isset($params[$key]) && $params[$key] !== '') $keep[$key] = $params[$key];
  $ctx->client = $client;
  try {
    coreui_team_bridge_oauth_server($ctx)->validateAuthorizationRequest(coreui_team_bridge_oauth_psr_authorize($urls, $keep));
  } catch (OAuthServerException $e) {
    $why = [substr(preg_replace('/[^a-z_]/', '', $e->getErrorType()) ?: 'invalid_request', 0, 40), null];
    if ($e->hasRedirect()) {
      $location = $e->generateHttpResponse((new Psr17Factory())->createResponse())->getHeaderLine('Location');
      return [$client, $keep, coreui_team_bridge_oauth_redirect(coreui_team_bridge_oauth_with_iss($location, $urls['issuer'])), $why];
    }
    return [$client, $keep, coreui_team_bridge_oauth_page_error($urls, 'invalid_request'), $why];
  }
  return [$client, $keep, null, ['started', null]];
}

/**
 * GET /oauth/authorize: checks the request and sends the browser to the connect page with it sealed.
 * 0.9.62: the outcome goes into the owner's list of sign-in attempts (a request that names no application
 * by a valid address is not noted), with the resource the client named when that was the problem.
 */
function coreui_team_bridge_oauth_authorize(CoreuiTbOauthContext $ctx, string $query, int $now, ?string $network = null): array {
  try {
    $params = coreui_team_bridge_oauth_params($query);
  } catch (CoreuiTeamBridgeOauthError) {
    return coreui_team_bridge_oauth_page_error($ctx->urls, 'invalid_request');
  }
  [, $keep, $stop, $why] = coreui_team_bridge_oauth_authorize_check($ctx, $params);
  coreui_team_bridge_oauth_attempt_note($ctx->pdo, 'authorize', $network, $params['client_id'] ?? null, $params['redirect_uri'] ?? null, $why[0], $why[1],
    $why[0] === 'invalid_target' ? ($params['resource'] ?? '(none)') : null, $now);
  if ($stop !== null) return $stop;
  return coreui_team_bridge_oauth_redirect($ctx->urls['connect'] . '#request=' . coreui_team_bridge_oauth_request_seal($keep, $now));
}

/** The connect page's request again, checked again from the start (the client's document may have changed). */
function coreui_team_bridge_oauth_pending_check(CoreuiTbOauthContext $ctx, mixed $handle, int $now): array {
  $params = coreui_team_bridge_oauth_request_open($handle, $now);
  [$client, $keep, $stop] = coreui_team_bridge_oauth_authorize_check($ctx, $params);
  if ($stop !== null || $client === null) coreui_team_bridge_fail('request_invalid', 409);
  return [$client, $keep];
}

/** Counts a wrong connection code; true when this network (or everyone together) tried too often. */
function coreui_team_bridge_oauth_code_blocked(PDO $pdo, ?string $network, int $add, int $now): bool {
  $all = coreui_abuse_count($pdo, coreui_abuse_key($pdo, 'team_bridge_oauth_code', '*'), COREUI_TEAM_BRIDGE_OAUTH_CODE_WINDOW, $add, $now);
  $mine = $network === null ? ['n' => 0] : coreui_abuse_count($pdo, coreui_abuse_key($pdo, 'team_bridge_oauth_code', $network), COREUI_TEAM_BRIDGE_OAUTH_CODE_WINDOW, $add, $now);
  return $all['n'] >= COREUI_TEAM_BRIDGE_OAUTH_CODE_FAILS_ALL || $mine['n'] >= COREUI_TEAM_BRIDGE_OAUTH_CODE_FAILS;
}

/** The scopes as the connect page names them: the bridge's own words (read, write, confirm). */
function coreui_team_bridge_oauth_scope_names(array $oauth): array {
  $out = [];
  foreach ($oauth as $scope) if (isset(COREUI_TEAM_BRIDGE_OAUTH_SCOPES[$scope])) $out[] = COREUI_TEAM_BRIDGE_OAUTH_SCOPES[$scope];
  return $out;
}

/**
 * The connect page (POST api/team_bridge_oauth.php?step=...), JSON in and out:
 *   pending {request}        who asks: the client's name and host, where the browser goes back, what it asks for
 *   preview {request, code}  what the connection code gives: participant, scopes and days (nothing is spent)
 *   approve {request, code}  spends the code, makes the connection and sends the browser back with a code
 *   deny    {request}        sends the browser back with access_denied
 * Every way back to the client carries state and iss. Wrong codes count per network and in all.
 */
function coreui_team_bridge_oauth_connect(CoreuiTbOauthContext $ctx, string $step, array $in, ?string $network, int $now): array {
  $pdo = $ctx->pdo;
  try {
    foreach (array_keys($in) as $key) if (!in_array($key, ['request', 'code'], true)) coreui_team_bridge_fail('unknown_field', 422);
    if ($step === 'deny') {
      [, $keep] = coreui_team_bridge_oauth_pending_check($ctx, $in['request'] ?? null, $now);
      coreui_team_bridge_oauth_attempt_note($pdo, 'connect', $network, $keep['client_id'] ?? null, $keep['redirect_uri'] ?? null, 'declined', null, null, $now);
      $location = coreui_team_bridge_oauth_redirect_url($keep['redirect_uri'], ['error' => 'access_denied',
        'error_description' => 'the connection was not confirmed', 'state' => $keep['state'] ?? null]);
      return coreui_team_bridge_oauth_answer(200, ['ok' => true, 'redirect' => coreui_team_bridge_oauth_with_iss($location, $ctx->urls['issuer'])]);
    }
    [$client, $keep] = coreui_team_bridge_oauth_pending_check($ctx, $in['request'] ?? null, $now);
    $requested = coreui_team_bridge_oauth_scope_list($keep['scope'] ?? null);
    if ($step === 'pending') {
      $asked = coreui_team_bridge_oauth_scope_names($requested);
      return coreui_team_bridge_oauth_answer(200, ['ok' => true, 'client' => ['name' => $client['client_name'], 'host' => $client['host'],
        'client_id' => $client['client_id']], 'redirect_host' => strtolower((string)parse_url($keep['redirect_uri'], PHP_URL_HOST)),
        'asks' => $asked === [] ? COREUI_TEAM_BRIDGE_TOKEN_SCOPES : $asked, 'refresh' => in_array(COREUI_TEAM_BRIDGE_OAUTH_OFFLINE, $requested, true),
        'resource' => $ctx->urls['resource']]);
    }
    if ($step !== 'preview' && $step !== 'approve') coreui_team_bridge_fail('unknown_action', 404);
    if (coreui_team_bridge_oauth_code_blocked($pdo, $network, 0, $now)) coreui_team_bridge_fail('too_many_attempts', 429);
    try {
      $invite = coreui_team_bridge_oauth_invite_find($pdo, $in['code'] ?? null);
    } catch (CoreuiTeamBridgeError $e) {
      if ($e->reason === 'invalid_code') coreui_team_bridge_oauth_code_blocked($pdo, $network, 1, $now);
      throw $e;
    }
    $granted = coreui_team_bridge_oauth_scope_grant($requested, $invite['scopes']);
    if ($granted === null) coreui_team_bridge_fail('scope_not_allowed', 422);
    if ($step === 'preview') {
      return coreui_team_bridge_oauth_answer(200, ['ok' => true, 'participant' => $invite['alias'], 'scopes' => $granted['bridge'],
        'days' => $invite['grant_days'], 'refresh' => in_array(COREUI_TEAM_BRIDGE_OAUTH_OFFLINE, $granted['oauth'], true)]);
    }
    $ctx->client = $client;
    $server = coreui_team_bridge_oauth_server($ctx);
    $request = $server->validateAuthorizationRequest(coreui_team_bridge_oauth_psr_authorize($ctx->urls, $keep));
    $location = coreui_team_bridge_tx($pdo, static function () use ($ctx, $pdo, $server, $request, $in, $client, $granted): string {
      $invite = coreui_team_bridge_oauth_invite_find($pdo, $in['code'] ?? null, true);
      $grant = coreui_team_bridge_oauth_grant_begin_tx($pdo, $invite, $client['client_id'], $granted['bridge']);
      $request->setUser(new CoreuiTbOauthUser($grant['subject']));
      $request->setScopes(array_map(static fn(string $id): ScopeEntityInterface => new CoreuiTbOauthScope($id), $granted['oauth']));
      $request->setAuthorizationApproved(true);
      $response = $server->completeAuthorizationRequest($request, (new Psr17Factory())->createResponse());
      coreui_team_bridge_audit($pdo, $invite['user_id'], $invite['agent_id'], 'oauth_connect', 'grant', $grant['grant_id'], 'ok');
      return $response->getHeaderLine('Location');
    });
    if ($location === '') throw new RuntimeException('team_bridge_oauth_no_location');
    coreui_team_bridge_oauth_attempt_note($pdo, 'connect', $network, $keep['client_id'] ?? null, $keep['redirect_uri'] ?? null, 'connected', null, null, $now);
    return coreui_team_bridge_oauth_answer(200, ['ok' => true, 'redirect' => coreui_team_bridge_oauth_with_iss($location, $ctx->urls['issuer'])]);
  } catch (CoreuiTeamBridgeError $e) {
    return coreui_team_bridge_oauth_answer($e->status, ['ok' => false, 'error' => $e->reason]);
  } catch (CoreuiTeamBridgeOauthError $e) {
    return coreui_team_bridge_oauth_answer(409, ['ok' => false, 'error' => 'request_invalid']);
  } catch (OAuthServerException) {
    return coreui_team_bridge_oauth_answer(409, ['ok' => false, 'error' => 'request_invalid']);
  }
}

/** The library's answer as CoreAI sends it: its status and body, its headers in their usual spelling, never cached. */
function coreui_team_bridge_oauth_psr_answer(\Psr\Http\Message\ResponseInterface $response): array {
  $headers = [];
  foreach ($response->getHeaders() as $name => $values) {
    $headers[implode('-', array_map('ucfirst', explode('-', strtolower((string)$name))))] = implode(', ', $values);
  }
  $headers['Cache-Control'] = 'no-store';
  $headers['Pragma'] = 'no-cache';
  return ['status' => $response->getStatusCode(), 'headers' => $headers, 'body' => (string)$response->getBody()];
}

/**
 * POST /oauth/token: the authorization code or a refresh token for an access token and the next refresh
 * token. Before the library: a form body with every parameter once, no Authorization header and no
 * client_secret (CoreAI accepts no shared secret), the resource of this installation when one is named, a
 * client the Inhaber lets in, and its proof (a signed assertion when it can sign). Afterwards: a code or
 * refresh token that came a second time ends its connection.
 */
function coreui_team_bridge_oauth_token(CoreuiTbOauthContext $ctx, array $req, ?string $network, int $now): array {
  $pdo = $ctx->pdo;
  $failKey = $network === null ? null : coreui_abuse_key($pdo, 'team_bridge_oauth_token', $network);
  if ($failKey !== null && coreui_abuse_count($pdo, $failKey, COREUI_TEAM_BRIDGE_OAUTH_CODE_WINDOW, 0, $now)['n'] >= COREUI_TEAM_BRIDGE_OAUTH_TOKEN_FAILS) {
    return coreui_team_bridge_oauth_answer(429, ['error' => 'slow_down', 'error_description' => 'too many failed requests'], ['Retry-After' => '900']);
  }
  $named = null; // the client the request names, for the owner's list of sign-in attempts (0.9.62)
  $failed = static function (array $answer, string $error, ?string $hint = null) use ($pdo, $failKey, $now, $network, &$named): array {
    if ($failKey !== null && $answer['status'] >= 400) coreui_abuse_count($pdo, $failKey, COREUI_TEAM_BRIDGE_OAUTH_CODE_WINDOW, 1, $now);
    coreui_team_bridge_oauth_attempt_note($pdo, 'token', $network, $named, null, substr(preg_replace('/[^a-z_]/', '', $error) ?: 'invalid_request', 0, 40), $hint, null, $now);
    return $answer;
  };
  try {
    if (($req['method'] ?? '') !== 'POST') coreui_team_bridge_oauth_fail('invalid_request', 'use POST', 405);
    if (preg_match('~^application/x-www-form-urlencoded\s*(;|$)~i', trim((string)($req['content_type'] ?? ''))) !== 1) {
      coreui_team_bridge_oauth_fail('invalid_request', 'send the parameters as a form');
    }
    if (strlen((string)($req['body'] ?? '')) > 16384) coreui_team_bridge_oauth_fail('invalid_request', 'the request is too large');
    if (($req['authorization'] ?? '') !== '') coreui_team_bridge_oauth_fail('invalid_client', 'CoreAI accepts no client secret', 401);
    $form = coreui_team_bridge_oauth_params((string)($req['body'] ?? ''));
    $named = $form['client_id'] ?? null;
    if ($named === null && is_string($form['client_assertion'] ?? null)) {
      try {
        $named = (new JwtParser(new JoseEncoder()))->parse($form['client_assertion'])->claims()->get('sub'); // checked below, only named here
      } catch (Throwable) {
        $named = null;
      }
    }
    if (isset($form['client_secret'])) coreui_team_bridge_oauth_fail('invalid_client', 'CoreAI accepts no client secret', 401);
    $grantType = $form['grant_type'] ?? '';
    if (!in_array($grantType, ['authorization_code', 'refresh_token'], true)) coreui_team_bridge_oauth_fail('unsupported_grant_type', 'authorization_code or refresh_token');
    if (isset($form['resource']) && $form['resource'] !== $ctx->urls['resource']) coreui_team_bridge_oauth_fail('invalid_target', 'the resource must be ' . $ctx->urls['resource']);
    $settings = coreui_team_bridge_settings($pdo);
    if ($settings['paused']) coreui_team_bridge_oauth_fail('temporarily_unavailable', 'the team bridge is paused', 503);
    $assertion = $form['client_assertion'] ?? null;
    $clientId = $form['client_id'] ?? null;
    if ($assertion !== null) {
      if (($form['client_assertion_type'] ?? '') !== COREUI_TEAM_BRIDGE_OAUTH_ASSERTION_TYPE) coreui_team_bridge_oauth_fail('invalid_client', 'unknown client_assertion_type', 401);
      try {
        $sub = (new JwtParser(new JoseEncoder()))->parse($assertion)->claims()->get('sub');
      } catch (Throwable) {
        $sub = null;
      }
      if (!is_string($sub) || ($clientId !== null && $clientId !== $sub)) coreui_team_bridge_oauth_fail('invalid_client', 'the client assertion names another client', 401);
      $clientId = $named = $sub;
    } elseif (isset($form['client_assertion_type'])) {
      coreui_team_bridge_oauth_fail('invalid_client', 'client_assertion is missing', 401);
    }
    if (!is_string($clientId) || $clientId === '') coreui_team_bridge_oauth_fail('invalid_client', 'client_id is missing', 401);
    $client = coreui_team_bridge_oauth_client($pdo, $clientId, $ctx->fetch);
    if ($client['auth_method'] === 'private_key_jwt') {
      if ($assertion === null) coreui_team_bridge_oauth_fail('invalid_client', 'this client must sign its token requests (private_key_jwt)', 401);
      coreui_team_bridge_oauth_assertion_check($ctx, $client, $assertion, $now);
    } elseif ($assertion !== null) {
      coreui_team_bridge_oauth_fail('invalid_client', 'this client does not sign its token requests', 401);
    }
    $ctx->client = $client;
    $body = $form;
    unset($body['client_assertion'], $body['client_assertion_type'], $body['resource']);
    $body['client_id'] = $client['client_id'];
    $psr = (new ServerRequest('POST', $ctx->urls['token'], ['Content-Type' => 'application/x-www-form-urlencoded']))->withParsedBody($body);
    $server = coreui_team_bridge_oauth_server($ctx);
    $response = coreui_team_bridge_tx($pdo, static fn() => $server->respondToAccessTokenRequest($psr, (new Psr17Factory())->createResponse()));
    if ($ctx->grant !== null) coreui_team_bridge_audit($pdo, $ctx->grant['user_id'], $ctx->grant['agent_id'], 'oauth_token', 'grant', $ctx->grant['grant_id'], 'ok', $grantType === 'refresh_token' ? 'refresh' : 'code', false);
    if ($grantType === 'authorization_code') coreui_team_bridge_oauth_attempt_note($pdo, 'token', $network, $named, null, 'issued', null, null, $now);
    return coreui_team_bridge_oauth_psr_answer($response);
  } catch (CoreuiTeamBridgeOauthError $e) {
    return $failed(coreui_team_bridge_oauth_error_answer($e), $e->error, $e->hint);
  } catch (OAuthServerException $e) {
    if ($ctx->reuse !== null) {
      $reuse = $ctx->reuse;
      coreui_team_bridge_tx($pdo, static function () use ($pdo, $reuse): void {
        if (coreui_team_bridge_oauth_grant_end_tx($pdo, $reuse['user_id'], $reuse['grant_id'], 'reuse')) {
          coreui_team_bridge_audit($pdo, $reuse['user_id'], $reuse['agent_id'], 'oauth_token', 'grant', $reuse['grant_id'], 'refused', 'token_reuse');
        }
      });
    } elseif ($ctx->grant !== null) {
      coreui_team_bridge_audit($pdo, $ctx->grant['user_id'], $ctx->grant['agent_id'], 'oauth_token', 'grant', $ctx->grant['grant_id'], 'refused',
        substr($e->getErrorType(), 0, 40), false);
    }
    return $failed(coreui_team_bridge_oauth_psr_answer($e->generateHttpResponse((new Psr17Factory())->createResponse())), $e->getErrorType());
  }
}

/**
 * Routes one request of the sign-in. $req: method, path (of the address, without the query), query (raw),
 * body (raw), content_type, authorization, and step for the connect page. $fetch replaces the network in
 * the self-test. Returns ['status', 'headers', 'body'].
 */
function coreui_team_bridge_oauth_handle(PDO $pdo, array $req, ?string $network = null, ?callable $fetch = null, ?string $address = null, ?int $now = null): array {
  $urls = coreui_team_bridge_oauth_urls($address);
  if ($urls === null) return coreui_team_bridge_oauth_answer(404, ['error' => 'not_available', 'error_description' => 'CoreAI has no HTTPS address without a path']);
  $ctx = new CoreuiTbOauthContext($pdo, $urls, $fetch ?? 'coreui_team_bridge_oauth_http_get');
  $now = $now ?? time();
  $path = (string)($req['path'] ?? '');
  $method = (string)($req['method'] ?? 'GET');
  if ($path === COREUI_TEAM_BRIDGE_OAUTH_AS_METADATA_PATH) {
    return $method === 'GET' ? coreui_team_bridge_oauth_answer(200, coreui_team_bridge_oauth_metadata($urls), ['Cache-Control' => 'max-age=300'])
      : coreui_team_bridge_oauth_answer(405, ['error' => 'invalid_request'], ['Allow' => 'GET']);
  }
  if ($path === COREUI_TEAM_BRIDGE_OAUTH_RESOURCE_METADATA_PATH || $path === COREUI_TEAM_BRIDGE_OAUTH_RESOURCE_METADATA_PATH . COREUI_TEAM_BRIDGE_MCP_PATH) {
    return $method === 'GET' ? coreui_team_bridge_oauth_answer(200, coreui_team_bridge_oauth_resource_metadata($urls), ['Cache-Control' => 'max-age=300'])
      : coreui_team_bridge_oauth_answer(405, ['error' => 'invalid_request'], ['Allow' => 'GET']);
  }
  if ($path === COREUI_TEAM_BRIDGE_OAUTH_AUTHORIZE_PATH) {
    return $method === 'GET' ? coreui_team_bridge_oauth_authorize($ctx, (string)($req['query'] ?? ''), $now, $network)
      : coreui_team_bridge_oauth_answer(405, ['error' => 'invalid_request'], ['Allow' => 'GET']);
  }
  if ($path === COREUI_TEAM_BRIDGE_OAUTH_TOKEN_PATH) return coreui_team_bridge_oauth_token($ctx, $req, $network, $now);
  if ($path === '/api/team_bridge_oauth.php') {
    if ($method !== 'POST') return coreui_team_bridge_oauth_answer(405, ['ok' => false, 'error' => 'method_not_allowed'], ['Allow' => 'POST']);
    if (strlen((string)($req['body'] ?? '')) > 16384) return coreui_team_bridge_oauth_answer(413, ['ok' => false, 'error' => 'request_too_large']);
    try {
      $in = coreui_team_bridge_http_body('POST', (string)($req['content_type'] ?? ''), (string)($req['body'] ?? ''));
    } catch (CoreuiTeamBridgeError $e) {
      return coreui_team_bridge_oauth_answer($e->status, ['ok' => false, 'error' => $e->reason]);
    }
    return coreui_team_bridge_oauth_connect($ctx, (string)($req['step'] ?? ''), $in, $network, $now);
  }
  return coreui_team_bridge_oauth_answer(404, ['error' => 'not_found']);
}
