# Third-party libraries in CoreAI

CoreAI keeps these maintained libraries unchanged in `third_party/packages/`. Each keeps its own
licence; the licence text is in the file named below. They are used by the team bridge's OAuth
authorization server. `third_party/MANIFEST.json` lists version, commit and the checksum of every file.

| Package | Version | Licence | Licence text |
| --- | --- | --- | --- |
| defuse/php-encryption | v2.4.0 | MIT | `third_party/packages/defuse/php-encryption/LICENSE` |
| lcobucci/jwt | 5.6.2 | BSD-3-Clause | `third_party/packages/lcobucci/jwt/LICENSE` |
| league/event | 3.0.3 | MIT | `third_party/packages/league/event/LICENSE` |
| league/oauth2-server | 9.5.0 | MIT | `third_party/packages/league/oauth2-server/LICENSE` |
| league/uri | 7.10.1 | MIT | `third_party/packages/league/uri/LICENSE` |
| league/uri-interfaces | 7.10.1 | MIT | `third_party/packages/league/uri-interfaces/LICENSE` |
| nyholm/psr7 | 1.8.3 | MIT | `third_party/packages/nyholm/psr7/LICENSE` |
| psr/clock | 1.0.0 | MIT | `third_party/packages/psr/clock/LICENSE` |
| psr/event-dispatcher | 1.0.0 | MIT | `third_party/packages/psr/event-dispatcher/LICENSE` |
| psr/http-factory | 1.1.0 | MIT | `third_party/packages/psr/http-factory/LICENSE` |
| psr/http-message | 2.0 | MIT | `third_party/packages/psr/http-message/LICENSE` |
| psr/http-server-handler | 1.0.2 | MIT | `third_party/packages/psr/http-server-handler/LICENSE` |
| psr/http-server-middleware | 1.0.2 | MIT | `third_party/packages/psr/http-server-middleware/LICENSE` |

Required by a package but not kept, because it has no PHP code to load: paragonie/random_compat.
