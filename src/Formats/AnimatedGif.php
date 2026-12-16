<?php

namespace Cleup\Pixie\Formats;

use GdImage;

/**
 * Pure PHP animated GIF parser and encoder.
 *
 * Provides native animated GIF support without external binaries:
 * reads frame delays, disposal methods, loop count and transparency,
 * and assembles GD-produced single-frame images back into an animation.
 * Gifsicle, when enabled, is applied afterwards as an optional optimizer.
 */
class AnimatedGif
{
    /**
     * Parse GIF binary data into structure info.
     *
     * @param string $bytes GIF binary data
     * @return array|null Array with canvas size, loop count and frames or null on failure
     */
    public static function parse(string $bytes): ?array
    {
        if (strlen($bytes) < 13 || !preg_match('/^GIF8[79]a$/', substr($bytes, 0, 6))) {
            return null;
        }

        $length = strlen($bytes);
        $offset = 6;
        $width = unpack('v', substr($bytes, $offset, 2))[1];
        $height = unpack('v', substr($bytes, $offset + 2, 2))[1];
        $screenPacked = ord($bytes[$offset + 4]);
        $offset += 7;

        $globalColorTable = null;

        if ($screenPacked & 0x80) {
            $size = 3 * (2 ** (($screenPacked & 0x07) + 1));

            if ($offset + $size > $length) {
                return null;
            }

            $globalColorTable = substr($bytes, $offset, $size);
            $offset += $size;
        }

        $frames = [];
        $loop = null;
        $pendingGce = null;

        while ($offset < $length) {
            $blockType = ord($bytes[$offset]);

            if ($blockType === 0x3B) {
                break;
            }

            if ($blockType === 0x21) {
                if ($offset + 2 > $length) {
                    break;
                }

                $extensionLabel = ord($bytes[$offset + 1]);
                $offset += 2;

                if ($extensionLabel === 0xF9) {
                    if ($offset >= $length) {
                        break;
                    }

                    $size = ord($bytes[$offset]);

                    if ($offset + $size + 2 > $length) {
                        break;
                    }

                    if ($size >= 4) {
                        $graphicControlPacked = ord($bytes[$offset + 1]);
                        $pendingGce = [
                            'disposal' => ($graphicControlPacked >> 2) & 0x07,
                            'delay' => unpack('v', substr($bytes, $offset + 2, 2))[1],
                            'transparentIndex' => ($graphicControlPacked & 1)
                                ? ord($bytes[$offset + 4])
                                : -1,
                        ];
                    }
                    $offset += $size + 2;
                } elseif ($extensionLabel === 0xFF) {
                    if ($offset >= $length) {
                        break;
                    }

                    $size = ord($bytes[$offset]);

                    if ($offset + $size + 1 > $length) {
                        break;
                    }

                    $applicationId = substr($bytes, $offset + 1, $size);
                    $offset += $size + 1;
                    $data = self::readSubBlocks($bytes, $offset);

                    if (
                        substr($applicationId, 0, 11) === 'NETSCAPE2.0' &&
                        strlen($data) >= 3 &&
                        ord($data[0]) === 1
                    ) {
                        $loop = unpack('v', substr($data, 1, 2))[1];
                    }
                } else {
                    self::readSubBlocks($bytes, $offset);
                }

                continue;
            }

            if ($blockType === 0x2C) {
                $offset++;

                if ($offset + 9 > $length) {
                    break;
                }

                [$left, $top, $frameWidth, $frameHeight] = array_values(
                    unpack('v4', substr($bytes, $offset, 8))
                );

                $flags = ord($bytes[$offset + 8]);
                $offset += 9;

                $activeColorTable = null;

                if ($flags & 0x80) {
                    $size = 3 * (2 ** (($flags & 0x07) + 1));

                    if ($offset + $size > $length) {
                        break;
                    }

                    $activeColorTable = substr($bytes, $offset, $size);
                    $offset += $size;
                }

                if ($offset >= $length) {
                    break;
                }

                $minimumCodeSize = ord($bytes[$offset]);
                $offset++;
                $imageData = self::readSubBlocks($bytes, $offset);

                $frames[] = [
                    'left' => $left,
                    'top' => $top,
                    'width' => $frameWidth,
                    'height' => $frameHeight,
                    'interlaced' => ($flags & 0x40) !== 0,
                    'colorTable' => $activeColorTable,
                    'minimumCodeSize' => $minimumCodeSize,
                    'imageData' => $imageData,
                    'delay' => $pendingGce['delay'] ?? 0,
                    'disposal' => $pendingGce['disposal'] ?? 0,
                    'transparentIndex' => $pendingGce['transparentIndex'] ?? -1,
                ];

                $pendingGce = null;
                continue;
            }

            return count($frames) > 0 ? self::result(
                $frames,
                $loop,
                $width,
                $height,
                $globalColorTable
            ) : null;
        }

        if (count($frames) === 0) {
            return null;
        }

        return self::result(
            $frames,
            $loop,
            $width,
            $height,
            $globalColorTable
        );
    }

    /**
     * Check whether GIF binary data contains more than one frame.
     *
     * @param string $bytes GIF binary data
     * @return bool
     */
    public static function isAnimated(string $bytes): bool
    {
        $parsed = self::parse($bytes);

        return $parsed !== null && count($parsed['frames']) > 1;
    }

    /**
     * Convert a frame to a truecolor image with an alpha channel.
     *
     * Palette images return their palette *index* from imagecolorat(),
     * so their values must never be interpreted as packed RGB. This
     * helper keeps palette frames from being treated as truecolor and
     * preserves palette transparency (imagecolortransparent()).
     *
     * @param GdImage $frame Frame image
     * @return GdImage Truecolor image (the same instance when already
     *         truecolor)
     */
    public static function toTrueColor(GdImage $frame): GdImage
    {
        if (imageistruecolor($frame)) {
            return $frame;
        }

        $width = imagesx($frame);
        $height = imagesy($frame);
        $output = imagecreatetruecolor($width, $height);
        imagealphablending($output, false);
        imagesavealpha($output, true);
        imagefill(
            $output,
            0,
            0,
            imagecolorallocatealpha($output, 0, 0, 0, 127)
        );

        $transparentIndex = imagecolortransparent($frame);
        $palette = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $index = imagecolorat($frame, $x, $y);

                if ($index === $transparentIndex) {
                    continue;
                }

                if (!isset($palette[$index])) {
                    $color = imagecolorsforindex($frame, $index);

                    if ($color === false) {
                        continue;
                    }

                    $palette[$index] = imagecolorallocatealpha(
                        $output,
                        $color['red'],
                        $color['green'],
                        $color['blue'],
                        $color['alpha']
                    );
                }

                imagesetpixel($output, $x, $y, $palette[$index]);
            }
        }

        imagealphablending($output, true);

        return $output;
    }

    /**
     * Build independently decodable single-frame GIF bytes
     * from a parsed frame (used to decode frames with GD).
     *
     * @param array $frame Frame from self::parse()
     * @param string|null $globalColorTable Global color table bytes
     * @param int $canvasWidth Canvas width
     * @param int $canvasHeight Canvas height
     * @return string
     */
    public static function buildFrameGif(
        array $frame,
        ?string $globalColorTable,
        int $canvasWidth,
        int $canvasHeight
    ): string {
        $output = 'GIF89a' .
            pack('vv', $canvasWidth, $canvasHeight) .
            "\x70\x00\x00";

        $transparentIndex = $frame['transparentIndex'];

        if (
            $frame['delay'] > 0 ||
            $frame['disposal'] > 0 ||
            $transparentIndex >= 0
        ) {
            $controlPacked = ($frame['disposal'] << 2) |
                ($transparentIndex >= 0 ? 1 : 0);

            $output .= "\x21\xF9\x04" . chr($controlPacked) .
                pack('v', $frame['delay'])
                . chr(max(0, $transparentIndex)) . "\x00";
        }

        $activeColorTable = $frame['colorTable'] ?? $globalColorTable;
        $flags = 0;

        if ($activeColorTable !== null) {
            $entries = (int) (strlen($activeColorTable) / 3);
            $flags |= 0x80 | ((int) round(log(max(2, $entries), 2)) - 1);
        }

        if ($frame['interlaced']) {
            $flags |= 0x40;
        }

        $output .= "\x2C" . pack(
            'vvvv',
            $frame['left'],
            $frame['top'],
            $frame['width'],
            $frame['height']
        ) . chr($flags);

        if ($activeColorTable !== null) {
            $output .= $activeColorTable;
        }

        $output .= chr($frame['minimumCodeSize'])
            . self::chunkData($frame['imageData'])
            . "\x00\x3B";

        return $output;
    }

    /**
     * Encode GD images into an animated GIF.
     *
     * @param GdImage[] $frames Full-canvas frame images
     * @param int[] $delays Frame delays
     * @param int|null $loop Loop count (0 = infinite, null = play once)
     * @param int $canvasWidth Canvas width
     * @param int $canvasHeight Canvas height
     * @param array|null $rects Optional per-frame source rectangles
     *        (['left','top','disposal']) for frames that were already
     *        cropped to the changed region by the caller
     * @return string GIF binary data or empty string on failure
     */
    public static function encode(
        array $frames,
        array $delays,
        ?int $loop,
        int $canvasWidth,
        int $canvasHeight,
        ?array $rects = null
    ): string {
        $output = 'GIF89a' .
            pack('vv', $canvasWidth, $canvasHeight)
            . "\x70\x00\x00";

        if ($loop !== null) {
            $output .= "\x21\xFF\x0BNETSCAPE2.0\x03\x01" .
                pack('v', $loop) . "\x00";
        }

        foreach ($frames as $i => $frame) {
            if (!$frame instanceof GdImage) {
                return '';
            }

            $chunks = self::extractFrameChunks($frame);

            if ($chunks === null) {
                return '';
            }

            $disposal = $chunks['disposal'];
            $descriptor = $chunks['descriptor'];

            if (isset($rects[$i]['left'], $rects[$i]['top'])) {
                $disposal = $rects[$i]['disposal'] ?? $disposal;
                $descriptor = pack(
                    'vv',
                    $rects[$i]['left'],
                    $rects[$i]['top']
                ) . substr($descriptor, 4);
            }

            $controlPacked = ($disposal << 2)
                | ($chunks['transparentIndex'] >= 0 ? 1 : 0);

            $activeColorTable = $chunks['colorTable'];

            if ($activeColorTable !== null) {
                $entries = (int) (strlen($activeColorTable) / 3);
                $sizeBits = (int) round(log(max(2, $entries), 2)) - 1;
                $flagsByte = ord($descriptor[8]);
                $flagsByte = ($flagsByte & 0x40) | 0x80 | ($sizeBits & 0x07);
                $descriptor = substr($descriptor, 0, 8) . chr($flagsByte);
            }

            $output .= "\x21\xF9\x04" . chr($controlPacked)
                . pack('v', $delays[$i] ?? 0)
                . chr(max(0, $chunks['transparentIndex'])) . "\x00"
                . "\x2C" . $descriptor;

            if ($activeColorTable !== null) {
                $output .= $activeColorTable;
            }

            $output .= chr($chunks['minimumCodeSize'])
                . self::chunkData($chunks['imageData'])
                . "\x00";
        }

        return $output . "\x3B";
    }

    /**
     * Decode a parsed frame into a truecolor GD image with alpha
     * transparency. GD's own GIF decoder compacts palettes and breaks
     * transparent indexes, so frames are decoded manually via LZW.
     *
     * @param array $frame Frame from self::parse()
     * @param string|null $globalColorTable Global color table bytes
     * @return GdImage|null
     */
    public static function decodeFrame(
        array $frame,
        ?string $globalColorTable
    ): ?GdImage {
        $activeColorTable = $frame['colorTable'] ?? $globalColorTable;

        if ($activeColorTable === null || $frame['width'] < 1 || $frame['height'] < 1) {
            return null;
        }

        $pixels = self::decodeLzw(
            $frame['imageData'],
            $frame['minimumCodeSize'],
            $frame['width'] * $frame['height']
        );

        if ($pixels === null) {
            return null;
        }

        $image = imagecreatetruecolor($frame['width'], $frame['height']);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill(
            $image,
            0,
            0,
            imagecolorallocatealpha($image, 0, 0, 0, 127)
        );

        $transparentIndex = $frame['transparentIndex'];
        $colorCount = intdiv(strlen($activeColorTable), 3);
        $colors = [];

        for ($i = 0; $i < $colorCount; $i++) {
            $colors[$i] = imagecolorallocate(
                $image,
                ord($activeColorTable[$i * 3]),
                ord($activeColorTable[$i * 3 + 1]),
                ord($activeColorTable[$i * 3 + 2])
            );
        }

        $rows = $frame['interlaced']
            ? self::interlacedRowOrder($frame['height'])
            : range(0, $frame['height'] - 1);

        $offset = 0;
        $length = strlen($pixels);
        $width = $frame['width'];

        foreach ($rows as $y) {
            for ($x = 0; $x < $width; $x++, $offset++) {
                if ($offset >= $length) {
                    return $image;
                }

                $index = ord($pixels[$offset]);

                if ($index === $transparentIndex || !isset($colors[$index])) {
                    continue;
                }

                imagesetpixel($image, $x, $y, $colors[$index]);
            }
        }

        return $image;
    }

    /**
     * Decode GIF LZW data into a binary string of palette indexes
     *
     * @param string $data Concatenated LZW data sub-blocks
     * @param int $minCodeSize LZW minimum code size
     * @param int $pixelCount Expected pixel count
     * @return string|null
     */
    private static function decodeLzw(
        string $data,
        int $minCodeSize,
        int $pixelCount
    ): ?string {
        if (
            $minCodeSize < 2 ||
            $minCodeSize > 11 ||
            $data === ''
        ) {
            return null;
        }

        $clearCode = 1 << $minCodeSize;
        $endCode = $clearCode + 1;
        $codeSize = $minCodeSize + 1;
        $nextCode = $endCode + 1;
        $prefix = [];
        $suffix = [];
        $output = '';
        $bitBuffer = 0;
        $bitCount = 0;
        $offset = 0;
        $length = strlen($data);
        $isFirst = true;
        $previousCode = 0;

        while (strlen($output) < $pixelCount) {
            while ($bitCount < $codeSize) {
                if ($offset >= $length) {
                    return $output;
                }

                $bitBuffer |= ord($data[$offset]) << $bitCount;
                $bitCount += 8;
                $offset++;
            }

            $currentCode = $bitBuffer & ((1 << $codeSize) - 1);
            $bitBuffer >>= $codeSize;
            $bitCount -= $codeSize;

            if ($currentCode === $clearCode) {
                $codeSize = $minCodeSize + 1;
                $nextCode = $endCode + 1;
                $isFirst = true;
                continue;
            }

            if ($currentCode === $endCode) {
                break;
            }

            if ($isFirst) {
                if ($currentCode >= $clearCode) {
                    return null;
                }

                $output .= chr($currentCode);
                $previousCode = $currentCode;
                $isFirst = false;
                continue;
            }

            if ($currentCode > $nextCode) {
                return null;
            }

            $codeToDecode = $currentCode;
            $isKwKwK = $currentCode === $nextCode;

            if ($isKwKwK) {
                $currentCode = $previousCode;
            }

            if ($currentCode >= $nextCode) {
                return null;
            }

            $stack = [];
            $prefixCode = $currentCode;

            while ($prefixCode >= $clearCode) {
                if (
                    !isset($prefix[$prefixCode]) ||
                    !isset($suffix[$prefixCode])
                ) {
                    return null;
                }

                $stack[] = $suffix[$prefixCode];
                $prefixCode = $prefix[$prefixCode];
            }

            $stack[] = $prefixCode;

            for ($i = count($stack) - 1; $i >= 0; $i--) {
                $output .= chr($stack[$i]);
            }

            if ($isKwKwK) {
                $output .= chr($prefixCode);
            }

            if ($nextCode < 4096) {
                $prefix[$nextCode] = $previousCode;
                $suffix[$nextCode] = $prefixCode;
                $nextCode++;

                if ($nextCode === (1 << $codeSize) && $codeSize < 12) {
                    $codeSize++;
                }
            }

            $previousCode = $codeToDecode;
        }

        return $output;
    }

    /**
     * Physical row order for interlaced GIF frames
     *
     * @param int $height Frame height
     * @return int[]
     */
    private static function interlacedRowOrder(int $height): array
    {
        $rows = [];

        foreach ([[0, 8], [4, 8], [2, 4], [1, 2]] as [$start, $step]) {
            for ($y = $start; $y < $height; $y += $step) {
                $rows[] = $y;
            }
        }

        return $rows;
    }

    /**
     * Collect result array of parse()
     */
    private static function result(
        array $frames,
        ?int $loop,
        int $width,
        int $height,
        ?string $globalColorTable
    ): array {
        return [
            'width' => $width,
            'height' => $height,
            'loop' => $loop,
            'globalColorTable' => $globalColorTable,
            'frames' => $frames,
        ];
    }

    /**
     * Read a sequence of data sub-blocks
     */
    private static function readSubBlocks(
        string $bytes,
        int &$offset
    ): string {
        $data = '';
        $length = strlen($bytes);

        while ($offset < $length) {
            $size = ord($bytes[$offset]);

            if ($size === 0) {
                $offset++;
                break;
            }

            $available = $length - $offset - 1;

            if ($size > $available) {
                $data .= substr($bytes, $offset + 1, max(0, $available));
                break;
            }

            $data .= substr($bytes, $offset + 1, $size);
            $offset += $size + 1;
        }

        return $data;
    }

    /**
     * Re-chunk raw data into GIF sub-blocks
     */
    private static function chunkData(string $data): string
    {
        $output = '';

        foreach (str_split($data, 255) as $chunk) {
            $output .= chr(strlen($chunk)) . $chunk;
        }

        return $output;
    }

    /**
     * Extract image chunks from a single-frame GIF produced by GD
     *
     * @param GdImage $frame Frame image
     * @return array|null
     */
    private static function extractFrameChunks(GdImage $frame): ?array
    {
        if (
            imageistruecolor($frame) &&
            self::hasTransparentPixels($frame)
        ) {
            $frame = self::frameToPalette($frame, 255);
        }

        ob_start();

        if (!imagegif($frame)) {
            ob_end_clean();
            return null;
        }

        $bytes = ob_get_clean();
        $length = strlen($bytes);

        if (
            $length < 14 ||
            !preg_match('/^GIF8[79]a$/', substr($bytes, 0, 6))
        ) {
            return null;
        }

        $offset = 6;
        $screenPacked = ord($bytes[$offset + 4]);
        $offset += 7;

        $globalColorTable = null;

        if ($screenPacked & 0x80) {
            $globalColorTable = substr(
                $bytes,
                $offset,
                3 * (2 ** (($screenPacked & 0x07) + 1))
            );
            $offset += strlen($globalColorTable);
        }

        $transparentIndex = -1;
        $disposal = 1;

        while ($offset < $length) {
            $blockType = ord($bytes[$offset]);

            if ($blockType === 0x3B) {
                break;
            }

            if ($blockType === 0x21) {
                $extensionLabel = ord($bytes[$offset + 1]);
                $offset += 2;

                if ($extensionLabel === 0xF9) {
                    $size = ord($bytes[$offset]);

                    if ($size >= 4) {
                        $graphicControlPacked = ord($bytes[$offset + 1]);
                        $disposal = ($graphicControlPacked >> 2) & 0x07;
                        $transparentIndex = ($graphicControlPacked & 1)
                            ? ord($bytes[$offset + 4])
                            : -1;
                    }

                    $offset += $size + 2;
                } else {
                    self::readSubBlocks($bytes, $offset);
                }

                continue;
            }

            if ($blockType === 0x2C) {
                $offset++;
                $descriptor = substr($bytes, $offset, 9);
                $flags = ord($bytes[$offset + 8]);
                $offset += 9;

                $activeColorTable = null;

                if ($flags & 0x80) {
                    $size = 3 * (2 ** (($flags & 0x07) + 1));
                    $activeColorTable = substr($bytes, $offset, $size);
                    $offset += $size;
                }

                $minimumCodeSize = ord($bytes[$offset]);
                $offset++;

                return [
                    'descriptor' => $descriptor,
                    'colorTable' => $activeColorTable ?? $globalColorTable,
                    'minimumCodeSize' => $minimumCodeSize,
                    'imageData' => self::readSubBlocks($bytes, $offset),
                    'transparentIndex' => $transparentIndex,
                    'disposal' => $disposal,
                ];
            }

            return null;
        }

        return null;
    }

    /**
     * Convert a truecolor frame to a palette image with binary
     * transparency. Frames whose color count fits the budget get an
     * exact palette; richer frames fall back to GD quantization.
     *
     * @param GdImage $frame Frame image
     * @param int $colors Palette color budget
     * @return GdImage
     */
    public static function frameToPalette(
        GdImage $frame,
        int $colors
    ): GdImage {
        $frame = self::toTrueColor($frame);
        $width = imagesx($frame);
        $height = imagesy($frame);
        $budget = max(2, min(254, $colors));
        $hasTransparency = false;
        $transparencyMap = str_repeat("\0", $width * $height);
        $uniqueColors = [];
        $offset = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++, $offset++) {
                $color = imagecolorat($frame, $x, $y);

                if ((($color >> 24) & 0x7F) >= 120) {
                    $transparencyMap[$offset] = "\1";
                    $hasTransparency = true;
                    continue;
                }

                $rgb = $color & 0xFFFFFF;

                if (!isset($uniqueColors[$rgb])) {
                    if (count($uniqueColors) >= $budget) {
                        return self::quantizeFrame($frame, $budget);
                    }

                    $uniqueColors[$rgb] = count($uniqueColors);
                }
            }
        }

        $palette = imagecreate($width, $height);
        $indexMap = [];

        foreach ($uniqueColors as $rgb => $i) {
            $indexMap[$rgb] = imagecolorallocate(
                $palette,
                ($rgb >> 16) & 0xFF,
                ($rgb >> 8) & 0xFF,
                $rgb & 0xFF
            );
        }

        $marker = null;

        if ($hasTransparency) {
            $markerRgb = self::pickUnusedColor($uniqueColors);
            $marker = imagecolorallocate(
                $palette,
                ($markerRgb >> 16) & 0xFF,
                ($markerRgb >> 8) & 0xFF,
                $markerRgb & 0xFF
            );
        }

        $offset = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++, $offset++) {
                if ($transparencyMap[$offset] === "\1") {
                    imagesetpixel($palette, $x, $y, $marker);
                    continue;
                }

                $rgb = imagecolorat($frame, $x, $y) & 0xFFFFFF;

                imagesetpixel($palette, $x, $y, $indexMap[$rgb]);
            }
        }

        if ($hasTransparency) {
            imagecolortransparent($palette, $marker);
        }

        return $palette;
    }

    /**
     * Quantize a frame to a smaller palette via GD, keeping binary
     * transparency exact. The transparency map is rebuilt here because
     * quantization can trigger mid-scan in frameToPalette.
     */
    private static function quantizeFrame(
        GdImage $frame,
        int $budget
    ): GdImage {
        $width = imagesx($frame);
        $height = imagesy($frame);
        $hasTransparency = false;
        $transparencyMap = str_repeat("\0", $width * $height);
        $usedColors = [];
        $offset = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++, $offset++) {
                $color = imagecolorat($frame, $x, $y);

                if ((($color >> 24) & 0x7F) >= 120) {
                    $transparencyMap[$offset] = "\1";
                    $hasTransparency = true;
                } else {
                    $usedColors[$color & 0xFFFFFF] = true;
                }
            }
        }

        $quantized = imagecreatetruecolor($width, $height);
        imagealphablending($quantized, false);
        imagesavealpha($quantized, true);
        imagefill(
            $quantized,
            0,
            0,
            imagecolorallocatealpha($quantized, 0, 0, 0, 127)
        );
        imagecopy($quantized, $frame, 0, 0, 0, 0, $width, $height);

        $markerRgb = self::pickUnusedColor($usedColors);
        $markerColor = imagecolorallocate(
            $quantized,
            ($markerRgb >> 16) & 0xFF,
            ($markerRgb >> 8) & 0xFF,
            $markerRgb & 0xFF
        );
        $offset = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++, $offset++) {
                if ($transparencyMap[$offset] === "\1") {
                    imagesetpixel($quantized, $x, $y, $markerColor);
                }
            }
        }

        imagetruecolortopalette($quantized, false, $budget);

        if ($hasTransparency) {
            $marker = imagecolorallocate(
                $quantized,
                ($markerRgb >> 16) & 0xFF,
                ($markerRgb >> 8) & 0xFF,
                $markerRgb & 0xFF
            );
            $offset = 0;

            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++, $offset++) {
                    if ($transparencyMap[$offset] === "\1") {
                        imagesetpixel($quantized, $x, $y, $marker);
                    }
                }
            }

            imagecolortransparent($quantized, $marker);
        }

        return $quantized;
    }

    /**
     * Pick a packed RGB value that is not used by the given color set
     *
     * @param array<int, mixed> $usedColors Used RGB values as keys
     * @param int $preferred Preferred candidate
     * @return int Packed 0xRRGGBB value
     */
    private static function pickUnusedColor(
        array $usedColors,
        int $preferred = 0xFE00FE
    ): int {
        if (!isset($usedColors[$preferred])) {
            return $preferred;
        }

        for ($i = 1; $i <= 0xFFFFFF; $i++) {
            $candidate = ($preferred + $i) & 0xFFFFFF;

            if (!isset($usedColors[$candidate])) {
                return $candidate;
            }
        }

        return $preferred;
    }

    /**
     * Check a frame for transparent pixels
     */
    private static function hasTransparentPixels(GdImage $frame): bool
    {
        if (!imageistruecolor($frame)) {
            return imagecolortransparent($frame) >= 0;
        }

        $width = imagesx($frame);
        $height = imagesy($frame);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (((imagecolorat($frame, $x, $y) >> 24) & 0x7F) >= 120) {
                    return true;
                }
            }
        }

        return false;
    }
}
