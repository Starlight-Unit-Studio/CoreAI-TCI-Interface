# Offline release verification

## Scope and current activation

The operator-invoked tools can sign and verify a versioned manifest of declared source-file bytes. They are separate from generated-media C2PA provenance and the private Studio public-source monitoring service. No application request, login, preload, worker loop or startup invokes the verifier. There is no licence telemetry, installation identifier, heartbeat, network fetch, registration requirement, remote lock or automatic legal action.

This implementation has been exercised with fresh temporary Ed25519 keys only. It provisions no production signing key, publishes no official public trust anchor and retroactively authenticates no existing release. Current installation/update paths keep their existing checks; they do not yet acquire or enforce signed manifests. Historical ZIP/SHA-256 pairs remain unchanged. Actual publisher-key custody, independently authenticated public-anchor distribution/rotation, signed release publication and update integration remain separate acceptance work.

The `signature` result means verification against a public key explicitly supplied by the operator. A key distributed only alongside an untrusted artifact does not prove Studio identity. Obtain and authenticate public anchors through an independently reviewed Studio channel before interpreting a signature as Studio provenance. There is deliberately no built-in test key or self-trusting key embedded in the manifest.

## Components

| Component | Responsibility |
| --- | --- |
| `tools/release_verification/crypto.py` | Local OpenSSL Ed25519 operations, domain separation and public-anchor identity; no URI/provider input or network operations. |
| `tools/release_verification/manifest.py` | Duplicate-free JSON, canonical UTF-8 payloads, strict source/protection schema and no-follow descriptor-relative source reads. |
| `tools/release_verification/verify.py` | Signature-first inspection, source/protected-marker findings and exact signed permission receipts. |
| `tools/coreai_release_sign.py` | Explicit signing from clean, committed, immutable Git blobs, or reviewed permission metadata. Never creates private keys or overwrites an existing output artifact. |
| `tools/coreai_release_verify.py` | Read-only local JSON diagnostics and exit status; no application enforcement. |
| `config/release-protection.json` | Default exact-byte policy for the Studio's root licence/notice files and required attribution markers in the six public pages. Existing branding tests remain separate and unchanged in purpose. |

Linux, Python 3, Git for source signing, OpenSSL with Ed25519 support and `/proc/self/fd` are required for these explicit tools. Verification needs only public keys; no production credential is needed for the selftest. The implementation uses OpenSSL's raw-message Ed25519 operation with a regular temporary message file. References: [OpenSSL pkeyutl](https://docs.openssl.org/3.3/man1/openssl-pkeyutl/), [OpenSSL pkey](https://docs.openssl.org/3.4/man1/openssl-pkey/), [RFC 8410](https://www.rfc-editor.org/rfc/rfc8410).

## Signed source contract

The envelope contains exactly `payload` and `signature`. The signature declares Ed25519, the SHA-256 identity of the external public SubjectPublicKeyInfo and a base64 signature. It covers a domain-separated, sorted, compact, UTF-8 JSON payload, not the incidental whitespace of the envelope. Duplicate JSON keys and unsupported schemas are rejected. Release and permission signatures use different fixed domains.

A release payload binds the product, numeric version, exact Git commit, declared relative source paths and SHA-256 byte digests, and protected-path rules. The signed `coreai.install-source.v1` profile follows the installer export: Git/GitHub metadata, historical release packages and runtime/user stores are outside its declared footprint. A regression compares this profile with the actual installer exclusions, so changes require explicit review rather than false modification reports for a normal self-installation. The source signer reads immutable blobs from that commit, rejects dirty tracked source and checks the head again before signing. It excludes repository-only GitHub/release material and tracked runtime `.gitkeep` placeholders; runtime/private paths, symlink entries and unsupported Git entry types refuse source signing. Output must be outside the source checkout. The default protection rules must be reviewed before a production signing operation.

The diagnostic scope is **signed declared source-file bytes**. Additional/unlisted files and filesystem metadata such as executable permission bits are not assessed. This is not a complete archive/container digest, a whole-host audit, a malware scan or proof that no additional code can execute. A full ZIP/archive signature and a reproducible signed release pipeline remain follow-up work. An `unchanged` source result must be read with this scope, not as proof that an entire installation is pristine or currently the latest release.

The verifier authenticates the envelope before accessing source paths. It refuses traversal, runtime/private stores and unsupported links or file types. A selected root may be an operator-chosen resolved directory; internal directory and file components are opened without following links. Missing/unreadable content becomes a local finding rather than an authorization to access other paths.

## Diagnostics and permitted modifications

| Result | Meaning | Exit |
| --- | --- | --- |
| Verified signature, unchanged declared bytes | Supplied anchor verifies the payload and listed bytes match. Unlisted files/metadata remain outside scope. | `0` |
| Verified signature, modified source | Declared bytes differ. Normal code, translations and operator changes are not automatically licence violations. | `2` |
| Signature unverified or manifest unavailable/unsupported | Authenticity or usable schema is not established; source is not assessed from that metadata. | `3` |
| Protected content/marker missing or changed; unsafe/unreadable path | Human review is needed. This is not a legal finding or a remote/application lock. | `4` |

Every report retains `legal_status: not_determined`. Exact protected licence bytes are distinguished from marker-only UI rules. Permitted UI/code changes that retain the declared markers produce integrity differences without an automatic protected-rule finding. Third-party files outside the Studio protection rules have source-integrity diagnostics only; their own licences still apply. The verifier cannot establish monetisation, legal entitlement, complete visual branding visibility, or the absence of an individual written permission.

## Individual written permissions

After the rights holder reviews a written permission, the signing tool can represent its narrow technical scope in a separate signed receipt. It contains an opaque reference to the separately retained decision, exact release payload digest, expiry and explicit path/finding/current-byte-digest grants. An allowed missing file must be represented explicitly with `absent`. No customer names, contract text or contact details belong in this metadata. Keep it private where appropriate.

Only an authenticated, unexpired receipt for that exact release and exact observed bytes changes the matching protected finding to `exception_approved`. Unsigned, wrong-key, wrong-release, expired or differently scoped metadata cannot waive a finding. An approved exception never changes a modified snapshot back to an original one. Unsafe source traversal is never waived. Local JSON alone is not proof of permission, and offline verification cannot discover external revocation decisions by itself.

## Key custody and rotation

Do not put production private keys in the repository, installer, application storage, chat, release ZIP or manifest. The signer accepts an existing local unencrypted Ed25519 PEM key owned by the invoking Studio user with no group/other permission bits. Its temporary files contain the message/signature/public key, never a copy of the private key. Encrypted-key/HSM/agent integration is not implemented in this slice. Establish the authorized Studio custody/backup process before provisioning a production key.

Public trust is configured explicitly per invocation using repeated `--trusted-key` arguments. During an independently authenticated rotation, the operator may supply the old and new accepted anchors; remove a revoked anchor from local trust according to the reviewed policy. An offline verifier cannot learn revocations or freshness without an independently maintained trust list. Do not silently adopt a public key carried by a downloaded artifact.

Typical verification inputs are a selected source root, signed manifest, independently authenticated public PEM anchor(s), and optional reviewed signed permission receipt(s). The CLI prints local metadata/findings only. Signer output paths are exclusive and mode 0600 by default; publishing an official release manifest is a separate deliberate Studio action.

## Acceptance

`scripts/release-verification-selftest.py` generates fresh temporary keys and exercises real OpenSSL signatures, tampering, unknown anchors, rotation, committed-source CLI signing, dirty source, immutable output, legitimate code/UI and third-party changes, protected files/markers, exact/expired/wrong-release permissions, domain separation, JSON ambiguity, private paths, links/FIFOs, CLI statuses and a Python network-denial/fixed-local-command fixture. Both preflights and strict CI execute the real test. Passing these fixtures does not establish a deployed official key chain or complete #459.
