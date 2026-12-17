<?php

namespace Cleup\Pixie\Optimizers;

use Cleup\Pixie\Formats\AnimatedGif;
use GdImage;

/**
 * Native animated GIF optimizer shared by all drivers.
 *
 * Takes full-canvas display snapshots of every frame and produces
 * optimized GIF binary data: one color palette shared by all frames
 * (no per-frame palette flicker) and diff-encoded frames cropped to
 * the changed region, which keeps sizes close to gifsicle -O2.
 */
class NativeGifOptimizer
{
    /**
     * Encode full-canvas frame snapshots into optimized GIF data.
     *
     * Frames may be truecolor or palette images; palette frames are
     * normalized to truecolor before palette and delta processing.
     *
     * @param GdImage[] $frames Display snapshots, one per frame
     * @param int[] $delays Frame delays
     * @param int|null $loop Loop count (0 = infinite, null = play once)
     * @param int $width Canvas width
     * @param int $height Canvas height
     * @param int $colors Palette color budget
     * @param int|null $quality Quality level, caps the budget relative
     *        to the actual source colors when below 95
     * @param int|null $toleranceOverride Lossy pixel tolerance; computed
     *        from $quality when null
     * @return string GIF binary data or empty string on failure
     */
    public function encodeFrames(
        array $frames,
        array $delays,
        ?int $loop,
        int $width,
        int $height,
        int $colors,
        ?int $quality = null,
        ?int $toleranceOverride = null
    ): string {
        if (empty($frames) || $width < 1 || $height < 1) {
            return '';
        }

        foreach ($frames as $i => $frame) {
            if (!$frame instanceof GdImage) {
                return '';
            }

            $frames[$i] = AnimatedGif::toTrueColor($frame);
        }

        $frames = $this->applySharedPalette($frames, $colors, $quality);

        $tolerance = $toleranceOverride
            ?? self::lossyTolerance($quality);

        $accumulated = $this->createTransparentCanvas($width, $height);
        $outFrames = [];
        $outRects = [];
        $outDelays = [];

        foreach ($frames as $i => $current) {
            $delta = $this->buildDeltaFrame(
                $accumulated,
                $current,
                $colors,
                $tolerance
            );

            if ($delta['erase']) {
                if (count($outFrames) > 0) {
                    $j = count($outFrames) - 1;

                    if (isset($frames[$j])) {
                        $outFrames[$j] = AnimatedGif::frameToPalette(
                            $frames[$j],
                            $colors
                        );
                    }

                    $outRects[$j] = ['left' => 0, 'top' => 0, 'disposal' => 2];
                }

                imagealphablending($accumulated, false);
                imagefilledrectangle(
                    $accumulated,
                    0,
                    0,
                    $width - 1,
                    $height - 1,
                    imagecolorallocatealpha($accumulated, 0, 0, 0, 127)
                );
                imagealphablending($accumulated, true);

                $delta = $this->buildDeltaFrame(
                    $accumulated,
                    $current,
                    $colors,
                    $tolerance
                );
            }

            if ($delta['empty']) {
                $outFrames[] = $this->createPlaceholderFrame();
                $outRects[] = ['left' => 0, 'top' => 0, 'disposal' => 1];
            } else {
                $outFrames[] = $delta['image'];
                $outRects[] = [
                    'left' => $delta['left'],
                    'top' => $delta['top'],
                    'disposal' => $delta['disposal'],
                ];
            }

            $outDelays[] = $delays[$i] ?? 0;

            $this->accumulateFrame($accumulated, $current, $tolerance);
        }

        if (PHP_VERSION_ID < 80500) {
            call_user_func('imagedestroy', $accumulated);
        }

        if (empty($outFrames)) {
            return '';
        }

        return AnimatedGif::encode(
            $outFrames,
            $outDelays,
            $loop,
            $width,
            $height,
            $outRects
        );
    }

    /**
     * Lossy pixel tolerance for a quality level: pixels whose color
     * distance is below it are treated as unchanged in delta frames
     * (the pure-PHP equivalent of gifsicle's --lossy threshold).
     *
     * @param int|null $quality Quality level
     */
    public static function lossyTolerance(?int $quality): int
    {
        if ($quality === null || $quality >= 95) {
            return 0;
        }

        return (int) round((100 - $quality) * 0.3);
    }

    /**
     * Encode with adaptive lossy escalation.
     *
     * Pure PHP cannot out-compress an already well-optimized GIF at
     * high quality, so a single fixed-tolerance pass may end up larger
     * than the source. When the first pass does not reduce the file,
     * the tolerance is escalated step by step (up to 100 - quality,
     * the range gifsicle's --lossy typically uses) until the result is
     * smaller than the source; the first winning tolerance keeps the
     * quality as close as possible to the requested level.
     *
     * @param GdImage[] $frames Display snapshots, one per frame
     * @param int[] $delays Frame delays
     * @param int|null $loop Loop count (0 = infinite, null = play once)
     * @param int $width Canvas width
     * @param int $height Canvas height
     * @param int $colors Palette color budget
     * @param int|null $quality Quality level
     * @param int|null $sourceSize Size in bytes of the untouched source
     *        GIF, when the output must not exceed it; null disables
     *        escalation (modified images have no such target)
     * @return string GIF binary data or empty string on failure
     */
    public function encodeFramesAdaptive(
        array $frames,
        array $delays,
        ?int $loop,
        int $width,
        int $height,
        int $colors,
        ?int $quality,
        ?int $sourceSize
    ): string {
        if ($quality === null || $quality >= 95 || $sourceSize === null || $sourceSize < 1) {
            return $this->encodeFrames(
                $frames,
                $delays,
                $loop,
                $width,
                $height,
                $colors,
                $quality
            );
        }

        $tolerance = self::lossyTolerance($quality);
        $maxTolerance = max($tolerance, 100 - $quality);
        $best = '';

        while (true) {
            $data = $this->encodeFrames(
                $frames,
                $delays,
                $loop,
                $width,
                $height,
                $colors,
                $quality,
                $tolerance
            );

            if ($data === '') {
                return $best;
            }

            if (strlen($data) < $sourceSize) {
                return $data;
            }

            if ($best === '' || strlen($data) < strlen($best)) {
                $best = $data;
            }

            if ($tolerance >= $maxTolerance) {
                return $best;
            }

            $tolerance = min(
                $maxTolerance,
                max($tolerance + 1, (int) round($tolerance * 1.5))
            );
        }
    }

    /**
     * Map all frames onto one shared palette so consecutive frames
     * cannot flicker from independent quantization
     *
     * @param GdImage[] $frames Frame images
     * @param int $colors Palette color budget
     * @param int|null $quality Quality level, caps the budget relative
     *        to the actual source colors when below 95
     * @return GdImage[] Palette-mapped frames
     */
    private function applySharedPalette(
        array $frames,
        int $colors,
        ?int $quality = null
    ): array {
        $budget = max(2, min(255, $colors));
        $frequency = [];

        foreach ($frames as $frame) {
            $frameWidth = imagesx($frame);
            $frameHeight = imagesy($frame);

            for ($y = 0; $y < $frameHeight; $y++) {
                for ($x = 0; $x < $frameWidth; $x++) {
                    $color = imagecolorat($frame, $x, $y);

                    if ((($color >> 24) & 0x7F) >= 120) {
                        continue;
                    }

                    $rgb = $color & 0xFFFFFF;
                    $frequency[$rgb] = ($frequency[$rgb] ?? 0) + 1;
                }
            }
        }

        $sourceColors = count($frequency);

        if (
            $quality !== null &&
            $quality < 95 &&
            $sourceColors > 2
        ) {
            $budget = max(
                2,
                min($budget, (int) floor($sourceColors * $quality / 100))
            );

            // Keep enough palette colors for good rendering; the output
            // size is controlled by the lossy frame tolerance instead
            $floor = $sourceColors >= 128
                ? ($quality < 50 ? 64 : 128)
                : min($sourceColors, 128);

            $budget = max(min($floor, 255), $budget);
        }

        if (count($frequency) <= $budget) {
            $paletteColors = array_keys($frequency);
        } else {
            arsort($frequency);

            $paletteColors = array_slice(
                array_keys($frequency),
                0,
                $budget
            );
        }

        $colorMap = [];
        $paletteSet = array_fill_keys($paletteColors, true);

        foreach (array_keys($frequency) as $rgb) {
            if (isset($paletteSet[$rgb])) {
                $colorMap[$rgb] = $rgb;
                continue;
            }

            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $nearestColor = null;
            $nearestDistance = PHP_INT_MAX;

            foreach ($paletteColors as $candidate) {
                $redDelta = $r - (($candidate >> 16) & 0xFF);
                $greenDelta = $g - (($candidate >> 8) & 0xFF);
                $blueDelta = $b - ($candidate & 0xFF);

                $distance = $redDelta * $redDelta +
                    $greenDelta * $greenDelta +
                    $blueDelta * $blueDelta;

                if ($distance < $nearestDistance) {
                    $nearestDistance = $distance;
                    $nearestColor = $candidate;

                    if ($distance === 0) {
                        break;
                    }
                }
            }

            $colorMap[$rgb] = $nearestColor ?? $paletteColors[0];
        }

        $paletteFrames = [];

        foreach ($frames as $frame) {
            $paletteFrames[] = $this->remapFrame($frame, $colorMap);
        }

        return $paletteFrames;
    }

    /**
     * Rebuild one frame as a truecolor image with alpha, with every
     * opaque color snapped to the shared palette
     *
     * @param GdImage $frame Source frame
     * @param array $colorMap Source RGB to palette RGB map
     * @return GdImage
     */
    private function remapFrame(
        GdImage $frame,
        array $colorMap
    ): GdImage {
        $width = imagesx($frame);
        $height = imagesy($frame);
        $remapped = imagecreatetruecolor($width, $height);
        imagealphablending($remapped, false);
        imagesavealpha($remapped, true);

        $transparent = imagecolorallocatealpha($remapped, 0, 0, 0, 127);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($frame, $x, $y);

                if ((($color >> 24) & 0x7F) >= 120) {
                    imagesetpixel($remapped, $x, $y, $transparent);
                    continue;
                }

                $rgb = $colorMap[$color & 0xFFFFFF];
                imagesetpixel($remapped, $x, $y, $rgb);
            }
        }

        imagealphablending($remapped, true);

        return $remapped;
    }

    /**
     * Build a palette frame containing only pixels that differ from
     * the accumulated canvas, cropped to the changed bounding box.
     *
     * @param GdImage $accumulated Canvas content before this frame
     * @param GdImage $current Full-canvas frame to encode
     * @param int $colors Palette color budget
     * @param int $tolerance Color distance treated as "unchanged"
     * @return array Frame descriptor with 'image', 'left', 'top',
     *         'disposal', 'empty' and 'erase' keys
     */
    private function buildDeltaFrame(
        GdImage $accumulated,
        GdImage $current,
        int $colors,
        int $tolerance = 0
    ): array {
        $tolerance2 = $tolerance * $tolerance * 3;
        $frameWidth = imagesx($current);
        $frameHeight = imagesy($current);
        $canvasWidth = imagesx($accumulated);
        $canvasHeight = imagesy($accumulated);

        $minX = $minY = PHP_INT_MAX;
        $maxX = $maxY = -1;
        $erase = false;
        $changed = 0;
        $total = $frameWidth * $frameHeight;

        for ($y = 0; $y < $frameHeight; $y++) {
            for ($x = 0; $x < $frameWidth; $x++) {
                $color = imagecolorat($current, $x, $y);
                $alpha = ($color >> 24) & 0x7F;

                if ($alpha >= 120) {
                    if (
                        !$erase &&
                        $x < $canvasWidth &&
                        $y < $canvasHeight &&
                        ((imagecolorat($accumulated, $x, $y) >> 24) & 0x7F) < 120
                    ) {
                        $erase = true;
                    }
                    continue;
                }

                if ($x >= $canvasWidth || $y >= $canvasHeight) {
                    $isChanged = true;
                } else {
                    $previousColor = imagecolorat($accumulated, $x, $y);
                    $isChanged = ((($previousColor >> 24) & 0x7F) >= 120)
                        || self::colorDistance2($previousColor, $color)
                            > $tolerance2;
                }

                if ($isChanged) {
                    $changed++;
                    if ($x < $minX) {
                        $minX = $x;
                    }
                    if ($x > $maxX) {
                        $maxX = $x;
                    }
                    if ($y < $minY) {
                        $minY = $y;
                    }
                    if ($y > $maxY) {
                        $maxY = $y;
                    }
                }
            }
        }

        if ($erase) {
            return ['empty' => true, 'erase' => true];
        }

        if ($maxX < 0) {
            return ['empty' => true, 'erase' => false];
        }

        if ($changed > $total * 0.5) {
            return [
                'image' => AnimatedGif::frameToPalette($current, $colors),
                'left' => 0,
                'top' => 0,
                'disposal' => 1,
                'empty' => false,
                'erase' => false,
            ];
        }

        $boxWidth = $maxX - $minX + 1;
        $boxHeight = $maxY - $minY + 1;
        $deltaImage = $this->createTransparentCanvas($boxWidth, $boxHeight);
        imagealphablending($deltaImage, true);

        for ($y = $minY; $y <= $maxY; $y++) {
            for ($x = $minX; $x <= $maxX; $x++) {
                $color = imagecolorat($current, $x, $y);

                if ((($color >> 24) & 0x7F) >= 120) {
                    continue;
                }

                if ($x < $canvasWidth && $y < $canvasHeight) {
                    $previousColor = imagecolorat($accumulated, $x, $y);

                    if (
                        ((($previousColor >> 24) & 0x7F) < 120) &&
                        self::colorDistance2($previousColor, $color)
                            <= $tolerance2
                    ) {
                        continue;
                    }
                }

                imagesetpixel(
                    $deltaImage,
                    $x - $minX,
                    $y - $minY,
                    $color & 0xFFFFFF
                );
            }
        }

        $palette = AnimatedGif::frameToPalette($deltaImage, $colors);

        if (PHP_VERSION_ID < 80500) {
            call_user_func('imagedestroy', $deltaImage);
        }

        return [
            'image' => $palette,
            'left' => $minX,
            'top' => $minY,
            'disposal' => 1,
            'empty' => false,
            'erase' => false,
        ];
    }

    /**
     * Move the accumulated canvas to the displayed state of the frame:
     * encoded pixels adopt the new color, skipped (within tolerance)
     * pixels keep the previous one so errors never accumulate
     */
    private function accumulateFrame(
        GdImage $accumulated,
        GdImage $current,
        int $tolerance
    ): void {
        imagealphablending($accumulated, false);

        if ($tolerance <= 0) {
            imagecopy(
                $accumulated,
                $current,
                0,
                0,
                0,
                0,
                imagesx($current),
                imagesy($current)
            );
            imagealphablending($accumulated, true);

            return;
        }

        $tolerance2 = $tolerance * $tolerance * 3;
        $transparent = imagecolorallocatealpha($accumulated, 0, 0, 0, 127);

        for ($y = 0; $y < imagesy($current); $y++) {
            for ($x = 0; $x < imagesx($current); $x++) {
                $c = imagecolorat($current, $x, $y);
                $p = imagecolorat($accumulated, $x, $y);
                $cTransparent = ((($c >> 24) & 0x7F) >= 120);
                $pTransparent = ((($p >> 24) & 0x7F) >= 120);

                if ($cTransparent && $pTransparent) {
                    continue;
                }

                if ($cTransparent) {
                    imagesetpixel($accumulated, $x, $y, $transparent);
                    continue;
                }

                if ($pTransparent) {
                    imagesetpixel($accumulated, $x, $y, $c & 0xFFFFFF);
                    continue;
                }

                if (self::colorDistance2($c, $p) <= $tolerance2) {
                    continue;
                }

                imagesetpixel($accumulated, $x, $y, $c & 0xFFFFFF);
            }
        }

        imagealphablending($accumulated, true);
    }

    /**
     * Squared RGB distance between two packed GD colors
     */
    private static function colorDistance2(int $a, int $b): int
    {
        $dr = (($a >> 16) & 0xFF) - (($b >> 16) & 0xFF);
        $dg = (($a >> 8) & 0xFF) - (($b >> 8) & 0xFF);
        $db = ($a & 0xFF) - ($b & 0xFF);

        return $dr * $dr + $dg * $dg + $db * $db;
    }

    /**
     * Create a transparent full-canvas image
     *
     * @param int $width Canvas width
     * @param int $height Canvas height
     * @return GdImage
     */
    private function createTransparentCanvas(
        int $width,
        int $height
    ): GdImage {
        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill(
            $canvas,
            0,
            0,
            imagecolorallocatealpha($canvas, 0, 0, 0, 127)
        );
        imagealphablending($canvas, true);

        return $canvas;
    }

    /**
     * Create a fully transparent placeholder frame for unchanged frames
     *
     * @return GdImage
     */
    private function createPlaceholderFrame(): GdImage
    {
        $frame = imagecreate(1, 1);

        imagecolortransparent(
            $frame,
            imagecolorallocate($frame, 0, 0, 0)
        );

        return $frame;
    }
}
