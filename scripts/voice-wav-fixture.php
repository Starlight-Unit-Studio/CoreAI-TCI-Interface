<?php
declare(strict_types=1);
/** Offline voice-service fixture: valid 8-bit PCM WAV with an exact inspectable payload. */
function coreui_test_wav(string $pcm): string {
  $pad = strlen($pcm) % 2 ? "\0" : '';
  return 'RIFF' . pack('V', 36 + strlen($pcm) + strlen($pad)) . 'WAVEfmt '
    . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . 'data' . pack('V', strlen($pcm)) . $pcm . $pad;
}
function coreui_test_wav_payload(string $wav): string {
  if (substr($wav,0,4) !== 'RIFF' || substr($wav,8,4) !== 'WAVE') throw new RuntimeException('Invalid WAV fixture');
  for ($offset=12; $offset+8<=strlen($wav);) {
    $size=unpack('V',substr($wav,$offset+4,4))[1];
    if ($offset+8+$size>strlen($wav)) throw new RuntimeException('Truncated WAV fixture');
    if (substr($wav,$offset,4)==='data') return substr($wav,$offset+8,$size);
    $offset+=8+$size+($size%2);
  }
  throw new RuntimeException('WAV fixture has no data chunk');
}
