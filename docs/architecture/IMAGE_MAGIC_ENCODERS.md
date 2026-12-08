# Magic image encoders

Magic is the uncensored/abliterated text-encoder profile; Standard keeps the
original Qwen encoder. The 4B diffusion model and VAE do not change.

Fresh Magic 4B preparation uses the public
[bartowski GGUF](https://huggingface.co/bartowski/mlabonne_Qwen3-4B-abliterated-GGUF),
from [mlabonne/Qwen3-4B-abliterated](https://huggingface.co/mlabonne/Qwen3-4B-abliterated),
which declares Apache-2.0. It is a distinct Qwen3-4B encoder, not a Ponpoke
repack. No HF account or token is needed for this file. The existing per-account
Magic/FLUX acknowledgement remains a separate application control.

| Property | Pinned value |
| --- | --- |
| File | `mlabonne_Qwen3-4B-abliterated-Q8_0.gguf` |
| Revision | `22253b429533b604f50239136fc6b03300bd9ac6` |
| SHA-256 | `cc86a17b751cc6246c4477d01da39d57b7707d4c5c2c9c06fdfaeb5a9c14b5bd` |
| Bytes | `4280405024` |
| Runtime identity | `qwen3-4b-abliterated-q8_0` |

Source metadata must match all three pins before a download. The complete file
must match SHA-256 before use. Cached public records must also match the pins;
symlinks, unrelated sources and lower-precision substitutions are rejected.
Existing verified Ponpoke files remain usable without a new download. The 9B
public mirror and legacy source paths are unchanged. Tokens are never sent to
public mirrors.

PNG provenance and diagnostics distinguish the actual encoder source. Historical
API case names and cache names remain compatible; A/B sends an explicit Standard
or Magic request and records the actual returned encoder identity.

## Executed compatibility checks

The public file was downloaded anonymously and its complete SHA-256 verified.
The anonymous application HEAD resolver returned the pinned revision, hash and
size. CoreAI's exact sd-cli/ggml revisions were built locally. A benign cartoon
fox prompt produced a coherent image at 256px, four steps, seed 42, six CPU
threads and mmap: 149.31 seconds, peak RSS 7308.5 MB. A 512 x 512 run with the
same encoder/runtime, four steps, seed 42, six threads and mmap also completed:
275.09 seconds, peak RSS 7833.3 MB, valid 344358-byte PNG, visually inspected.

The first 512px run without mmap completed all four sampling steps but was
terminated by SIGKILL during VAE decoding in the approximately 10 GB test
executor; no completed output was produced in that run. The successful 512px
check uses mmap to reduce memory pressure. This change does not add mmap or
alter production image runtime flags. These are limited functional
compatibility checks, not broad image-quality, safety or performance benchmarks
or a verified production hardware minimum. Target-server preflight and real
generation after deployment are still required.
