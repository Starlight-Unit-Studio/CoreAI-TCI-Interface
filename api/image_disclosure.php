<?php
declare(strict_types=1);

const COREUI_IMAGE_DISCLOSURE_OPACITY = 0.50;

/** A compact, antialiased disclosure layer. Production always uses the shipped
 * Rajdhani font; the optional local font dependency also permits failure tests.
 * Opacity applies once to the complete layer, including lettering and plate.
 */
function coreui_image_disclosure_layer(int $width, string $kind, ?string $fontFile = null): ?GdImage {
  if ($width < 64 || $width > 4096 || !in_array($kind, ['generated','modified'], true)
      || !function_exists('imagettfbbox') || !function_exists('imagettftext')) return null;
  $fontFile = $fontFile ?? dirname(__DIR__) . '/assets/fonts/rajdhani_700.ttf';
  if (!is_file($fontFile) || !is_readable($fontFile)) return null;
  $caption = $kind === 'modified' ? 'KI BEARBEITET' : 'KI GENERIERT';
  $scale = $width / 512;
  $sample = 4;
  $fontSize = 11 * $scale * $sample;
  $box = @imagettfbbox($fontSize, 0, $fontFile, $caption);
  if (!is_array($box)) return null;
  $minX = min($box[0], $box[2], $box[4], $box[6]);
  $maxX = max($box[0], $box[2], $box[4], $box[6]);
  $minY = min($box[1], $box[3], $box[5], $box[7]);
  $maxY = max($box[1], $box[3], $box[5], $box[7]);
  $padX = max(4, (int)round(4 * $scale * $sample));
  $padY = max(4, (int)round(2 * $scale * $sample));
  $w = $maxX - $minX + 2 * $padX + 1;
  $h = $maxY - $minY + 2 * $padY + 1;
  $large = coreui_image_disclosure_canvas($w, $h);
  imagealphablending($large, true);
  $background = imagecolorallocate($large, 10, 16, 31);
  $foreground = imagecolorallocate($large, 255, 255, 255);
  $cut = max(1, (int)round(2 * $scale * $sample));
  imagefilledpolygon($large, [$cut,0, $w-1,0, $w-1,$h-1-$cut, $w-1-$cut,$h-1, 0,$h-1, 0,$cut], $background);
  $drawn = @imagettftext($large, $fontSize, 0, $padX - $minX, $padY - $minY,
    $foreground, $fontFile, $caption);
  if (!is_array($drawn)) { imagedestroy($large); return null; }
  $layer = coreui_image_disclosure_canvas((int)ceil($w / $sample), (int)ceil($h / $sample));
  imagecopyresampled($layer, $large, 0, 0, 0, 0, imagesx($layer), imagesy($layer), $w, $h);
  imagedestroy($large);
  // Keep the antialiased edge coverage, then fade the whole rendered group.
  // GD stores alpha in 7 bits, so 50% is represented to within 1/127.
  for ($y = 0; $y < imagesy($layer); $y++) {
    for ($x = 0; $x < imagesx($layer); $x++) {
      $rgba = imagecolorat($layer, $x, $y);
      $coverage = 1 - ((($rgba >> 24) & 0x7f) / 127);
      $alpha = 127 - (int)round(127 * $coverage * COREUI_IMAGE_DISCLOSURE_OPACITY);
      imagesetpixel($layer, $x, $y, ($alpha << 24) | ($rgba & 0xffffff));
    }
  }
  return $layer;
}

/** Transparent truecolor surface with alpha preserved during resampling. */
function coreui_image_disclosure_canvas(int $width, int $height): GdImage {
  $image = imagecreatetruecolor($width, $height);
  imagealphablending($image, false);
  imagesavealpha($image, true);
  imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
  return $image;
}
