# Content origin and transparency

CoreAI 0.8.78 separates output provenance, verification evidence and context-dependent public disclosure. These controls are technical measures. They are not a legal certification of the product, its operator or a publication.

## Output coverage

| Output | Implemented evidence |
| --- | --- |
| New image-tool PNGs | Existing allowlisted IPTC/XMP fields, followed by a C2PA signature over the finished asset. Verified current-turn upload references are recorded as source ingredients. |
| Newly cached spoken parts and voice previews | C2PA-signed WAV, including read-aloud and cached live-conversation parts. PCM samples remain unchanged. The cache basis includes the provenance implementation. |
| Deep Research Markdown download | Signed receipt in a final Markdown comment, binding the exact preceding report and source list. |
| Chat Markdown export | Signed receipt with mixed content origin when assistant messages are included; user-only archives are not relabelled as generated prose. |
| Python-generated supported media | Finalisation before the durable file hash and manifest are recorded. PNG/JPEG/WebP, WAV/MP3/FLAC, MP4, PDF and SVG use the C2PA SDK. |
| Python-generated DOCX and Markdown | Signed receipt in an OOXML custom XML part or a Markdown comment. These receipts are a documented CoreAI format, not C2PA credentials. |
| Unchanged uploaded originals and source/configuration files | Exact known input hashes are retained. Executable/configuration source formats are not modified by the finaliser. |
| Ordinary chat and copied prose | Existing typed assistant/history records, plus optional exact comparison of submitted prose against the current account's last 1,000 accessible assistant replies. This is supplementary logging evidence, not a signature or authorship classifier. |

The generic Python tool records `tool_assisted`: it does not assert that every word or pixel in a computed artifact was model-generated. Unsupported artifact formats, nested archive contents, exported application renders and upstream model-inherent watermarking have not been comprehensively covered or assessed. Native video generation remains a separate planned capability; generic MP4 artifact handling is not a native video generator.

## Verification

Under **Settings > Data controls > Check AI origin**, a signed-in person selects a file. It is processed temporarily on the same CoreAI server, without being sent to a third-party verification site. The POST requires CSRF and is rate limited. The result can be downloaded as JSON, including the submitted file's SHA-256 and the detection method.

Verification distinguishes:

- A valid signature and asset/content binding.
- An invalid credential or content changed after signing.
- No readable credential, which does not establish human authorship.
- Exact image pixels matching a signed original in the current account, after metadata removal. The submitted file itself is explicitly not described as signed.
- Text matching a stored assistant reply. This does not establish who originally authored the text.

Image recovery checks at most 1,000 eligible owned image records. It verifies the stored original's C2PA credential and exact decoded pixels, including dimensions and alpha. Foreign accounts, locked chats, unsafe paths and unsigned stored sources cannot authenticate a recovery. Pixel changes, resizing, JPEG recompression, crops and screenshots are not covered by this exact matching technique. Only new outputs with a recorded pixel fingerprint participate; existing files are not rewritten.

Copied-prose matching excludes user messages, foreign accounts, locked/deleted chats and short common text. It only normalises line endings and a final newline. Paraphrases and other semantic variants are not detected. The detector never equates absence with a human origin or a history match with a cryptographic signature.

For local inspection without uploading to CoreAI, use the installed provenance Python runtime with `scripts/check-content-origin.py FILE`. The inspector reads the explicitly selected file and needs no signing key. Standard C2PA-aware tools can independently inspect supported media. DOCX/Markdown receipts use `coreai-content-origin/1`: SHA-256 over exact Markdown body bytes or a canonical ordered list of OOXML logical-part hashes, signed with ECDSA P-256/SHA-256 in DER format. The receipt includes its certificate and certificate fingerprint. A certificate supplied by the file is not automatically an independently trusted publisher identity.

## Identity, storage and network boundaries

The default identity is generated once per installation in `var/content-origin/identity.pem`, under an interprocess lock. It is not an account key. It is not copied into a model sandbox or an exported file. Keys use mode 0600; source updates retain the identity. Back up this directory privately when preserving installation identity. The PHP service and trusted artifact worker receive dedicated writable identity mounts; the application source remains read-only. Both installers and preflights perform a real PHP signing/verification probe with this persistent identity, separately from the isolated offline test keys. No model call is made for provenance operations.

Default signatures are self-signed. They prove integrity against the embedded key but do not establish an externally verified studio identity or a trusted signing time. Server operators can supply `COREUI_ORIGIN_KEY_FILE` and `COREUI_ORIGIN_CERT_FILE` in the signing service environment; both files must be private, regular files. The supported configured key is ECDSA P-256 with a matching C2PA-compatible certificate chain. A trusted identity still depends on the certificate issuer, chain and verifier trust policy.

`COREUI_ORIGIN_TIMESTAMP_URL` optionally selects an operator-configured HTTPS timestamp service. It is disabled by default. Verification disables remote-manifest and OCSP fetching; signing permits only the explicitly configured timestamp host. A timestamp service receives its protocol's digest request, not the original media file. No externally issued certificate, timestamp service subscription or Code of Practice signature is obtained automatically.

CoreAI's new assertions do not add prompts, account identifiers, source file paths or usernames. Automatic thumbnails are disabled. Existing source credential histories are retained and can contain assertions/resources supplied by their original issuer; review source credentials when a reference contains sensitive information. Keeping a source credential does not mean embedding a new copy of the complete reference image.

The PHP bridge uses isolated temporary files and an argument-array subprocess, not a shell command. The parser/signing child has CPU, memory, input and output limits; errors do not echo private parser details. Artifact finalisation runs after confirmed sandbox shutdown and before publication, outside the model sandbox. The final durable hash covers the actual marked bytes. A failed required finalisation withholds the affected output, rather than reporting an unmarked success.

## Public disclosure and evidence limits

Visible image captions still default off. A confirmed disclosure-duty choice retains the requested compact lower-left caption with 50% group opacity. A realistic appearance, an edit verb or a reference image is not a universal legal classifier. The UI identifies AI interaction in chat and live voice. Appropriate public disclosure depends on the intended use and audience; it need not always be burned into an image.

[Article 50](https://eur-lex.europa.eu/eli/reg/2024/1689/2026-07-27/eng) distinguishes provider marking/detection obligations from deployer disclosure duties. The [Commission guidelines C/2026/6005](https://publications.europa.eu/resource/cellar/caabe0cd-de39-11f1-ba80-01aa75ed71a1.0006.01/DOC_1) discuss exclusions, standard editing, proportionality and technical limitations. The [transparency Code of Practice](https://digital-strategy.ec.europa.eu/en/policies/code-practice-ai-generated-content) is a voluntary compliance route; CoreAI does not claim its adoption or certification.

Embedded metadata can be removed. C2PA detects changes to credentials/assets; it is not itself a robust invisible pixel/audio watermark. Exact private history matching addresses some losses and deliberately has limited scope. Third-party copies without retained credentials or access to the matching private history remain unknown. No broad robustness benchmark, inference watermark coverage, independent conformity assessment or whole-product legal clearance is established by these tests.

Executed checks are recorded in the PR and handover. Before productive acceptance, run the full matching Compose/Native preflight and perform actual new-image, speech, export and file-inspection checks on the target host. Regulatory evaluation must consider the actual provider/deployer roles, use cases, exceptions and these technical limits.
