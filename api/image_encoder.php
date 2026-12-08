<?php
declare(strict_types=1);

/** Public identifiers, distinct source identities and source licences. No caller-defined paths. */
const COREUI_IMAGE_ENCODERS = ['original', 'ponpoke-uncensored-q8_0', 'qwen3-4b-abliterated-q8_0'];

function coreui_image_encoder_is_magic(string $encoder): bool {
  return in_array($encoder, ['ponpoke-uncensored-q8_0', 'qwen3-4b-abliterated-q8_0'], true);
}

function coreui_image_encoder_component(array $meta): ?array {
  $source = (string)($meta['encoder_source'] ?? '');
  $known = [
    'ponpoke-uncensored-q8_0' => [
      'ponpoke/flux2-klein-4b-uncensored-text-encoder' => 'FLUX Non-Commercial License v2.1',
      'ponpoke/flux2-klein-9b-uncensored-text-encoder' => 'FLUX Non-Commercial License v2.1',
      'WANG-CC/flux2-klein-9b-uncensored-text-encoder-Q8_0-GGUF' => 'FLUX Non-Commercial License v2.1',
      'KM445/flux2-klein-9b-uncensored-text-encoder-Q8_0-GGUF' => 'FLUX Non-Commercial License v2.1',
    ],
    'qwen3-4b-abliterated-q8_0' => [
      'bartowski/mlabonne_Qwen3-4B-abliterated-GGUF' => 'Apache-2.0',
    ],
  ];
  $license = $known[(string)($meta['text_encoder'] ?? '')][$source] ?? null;
  if ($license === null || preg_match('~^[0-9a-f]{40}$~D', (string)($meta['encoder_revision'] ?? '')) !== 1
      || preg_match('~^[0-9a-f]{64}$~D', (string)($meta['encoder_sha256'] ?? '')) !== 1) return null;
  return ['repository'=>$source, 'revision'=>(string)$meta['encoder_revision'],
    'sha256'=>(string)$meta['encoder_sha256'], 'model_license'=>$license];
}
