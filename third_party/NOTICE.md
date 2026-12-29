# Third-party libraries in CoreAI

CoreAI keeps these maintained libraries unchanged in `third_party/packages/`. Each keeps its own
licence; the licence text is in the file named below, and a package's own notice beside it. They are
used by the team bridge's OAuth authorization server and its MCP access.
`third_party/MANIFEST.json` lists version, commit and the checksum of every file.

| Package | Version | Licence | Licence text | Notice |
| --- | --- | --- | --- | --- |
| defuse/php-encryption | v2.4.0 | MIT | `third_party/packages/defuse/php-encryption/LICENSE` | none |
| doctrine/deprecations | 1.2.0 | MIT | `third_party/packages/doctrine/deprecations/LICENSE` | none |
| lcobucci/jwt | 5.6.2 | BSD-3-Clause | `third_party/packages/lcobucci/jwt/LICENSE` | none |
| league/event | 3.0.3 | MIT | `third_party/packages/league/event/LICENSE` | none |
| league/oauth2-server | 9.5.0 | MIT | `third_party/packages/league/oauth2-server/LICENSE` | none |
| league/uri | 7.10.1 | MIT | `third_party/packages/league/uri/LICENSE` | none |
| league/uri-interfaces | 7.10.1 | MIT | `third_party/packages/league/uri-interfaces/LICENSE` | none |
| mcp/sdk | v0.10.0 | Apache-2.0 | `third_party/packages/mcp/sdk/LICENSE` | none |
| nyholm/psr7 | 1.8.3 | MIT | `third_party/packages/nyholm/psr7/LICENSE` | none |
| opis/json-schema | 2.6.3 | Apache-2.0 | `third_party/packages/opis/json-schema/LICENSE` | `third_party/packages/opis/json-schema/NOTICE` |
| opis/string | 2.2.0 | Apache-2.0 | `third_party/packages/opis/string/LICENSE` | `third_party/packages/opis/string/NOTICE` |
| opis/uri | 1.2.0 | Apache-2.0 | `third_party/packages/opis/uri/LICENSE` | none |
| php-http/discovery | 1.22.0 | MIT | `third_party/packages/php-http/discovery/LICENSE` | none |
| phpdocumentor/reflection-common | 2.2.1 | MIT | `third_party/packages/phpdocumentor/reflection-common/LICENSE` | none |
| phpdocumentor/reflection-docblock | 6.0.3 | MIT | `third_party/packages/phpdocumentor/reflection-docblock/LICENSE` | none |
| phpdocumentor/type-resolver | 2.1.1 | MIT | `third_party/packages/phpdocumentor/type-resolver/LICENSE` | none |
| phpstan/phpdoc-parser | 2.6.1 | MIT | `third_party/packages/phpstan/phpdoc-parser/LICENSE` | none |
| psr/clock | 1.0.0 | MIT | `third_party/packages/psr/clock/LICENSE` | none |
| psr/container | 2.0.2 | MIT | `third_party/packages/psr/container/LICENSE` | none |
| psr/event-dispatcher | 1.0.0 | MIT | `third_party/packages/psr/event-dispatcher/LICENSE` | none |
| psr/http-client | 1.0.3 | MIT | `third_party/packages/psr/http-client/LICENSE` | none |
| psr/http-factory | 1.1.0 | MIT | `third_party/packages/psr/http-factory/LICENSE` | none |
| psr/http-message | 2.0 | MIT | `third_party/packages/psr/http-message/LICENSE` | none |
| psr/http-server-handler | 1.0.2 | MIT | `third_party/packages/psr/http-server-handler/LICENSE` | none |
| psr/http-server-middleware | 1.0.2 | MIT | `third_party/packages/psr/http-server-middleware/LICENSE` | none |
| psr/log | 3.0.2 | MIT | `third_party/packages/psr/log/LICENSE` | none |
| symfony/deprecation-contracts | v3.8.1 | MIT | `third_party/packages/symfony/deprecation-contracts/LICENSE` | none |
| symfony/polyfill-uuid | v1.43.0 | MIT | `third_party/packages/symfony/polyfill-uuid/LICENSE` | none |
| symfony/uid | v7.4.26 | MIT | `third_party/packages/symfony/uid/LICENSE` | none |
| webmozart/assert | 2.6.0 | MIT | `third_party/packages/webmozart/assert/LICENSE` | none |

Required by a package but not kept, because it has no PHP code to load: paragonie/random_compat.
