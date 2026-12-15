<?php

namespace Cleup\Pixie\Formats;

use GdImage;

/**
 * Animated WEBP container parser, frame decoder and encoder.
 */
class AnimatedWebp
{
    /**
     * Encode GD frames into an animated WEBP container.
     *
     * Every frame is stored as a full-canvas WEBP image with "do not
     * blend" mode, so frames can be decoded independently without
     * depending on previous frame pixels.
     *
     * @param GdImage[] $frames Full-canvas frame snapshots
     * @param int[] $delays Frame delays in centiseconds
     * @param int|null $loop Loop count (0 = infinite, null = play once)
     * @param int $width Canvas width
     * @param int $height Canvas height
     * @param int $quality WEBP encoder quality (0-100)
     * @return string WEBP binary data or empty string on failure
     */
    public static function encode(
        array $frames,
        array $delays,
        ?int $loop,
        int $width,
        int $height,
        int $quality = 85
    ): string {
        if (empty($frames) || $width < 1 || $height < 1) {
            return '';
        }

        $quality = max(0, min(100, $quality));
        $hasAlpha = false;
        $frameChunks = [];

        foreach ($frames as $i => $frame) {
            if (!$frame instanceof GdImage) {
                return '';
            }

            $prepared = $frame;

            if (
                imagesx($frame) !== $width ||
                imagesy($frame) !== $height
            ) {
                $prepared = self::createTransparentCanvas($width, $height);
                imagealphablending($prepared, true);
                imagecopy(
                    $prepared,
                    $frame,
                    0,
                    0,
                    0,
                    0,
                    imagesx($frame),
                    imagesy($frame)
                );
            }

            ob_start();
            $written = imagewebp($prepared, null, $quality);
            $bytes = ob_get_clean();

            if ($prepared !== $frame) {
                if (PHP_VERSION_ID < 80500) {
                    call_user_func('imagedestroy', $prepared);
                }
            }

            if (!$written || !is_string($bytes) || $bytes === '') {
                return '';
            }

            $frameHasAlpha = false;
            $chunks = self::extractImageChunks($bytes, $frameHasAlpha);

            if ($chunks === null) {
                return '';
            }

            if ($frameHasAlpha) {
                $hasAlpha = true;
            }

            $frameChunks[] = $chunks;
        }

        $flags = 0x02 | ($hasAlpha ? 0x10 : 0);
        $vp8x = 'VP8X' . pack('V', 10)
            . chr($flags) . "\0\0\0"
            . self::writeUint24($width - 1)
            . self::writeUint24($height - 1);
        $loopCount = $loop === null ? 1 : max(0, min(65535, $loop));
        $anim = 'ANIM' . pack('V', 6)
            . pack('V', 0)
            . pack('v', $loopCount);

        $body = $vp8x . $anim;

        foreach ($frameChunks as $i => $chunks) {
            $duration = max(
                0,
                min(
                    0xFFFFFF,
                    (int) round((($delays[$i] ?? 0)) * 10)
                )
            );
            $payload = self::writeUint24(0)
                . self::writeUint24(0)
                . self::writeUint24($width - 1)
                . self::writeUint24($height - 1)
                . self::writeUint24($duration)
                . chr(2)
                . $chunks;
            $body .= 'ANMF' . pack('V', strlen($payload)) . $payload;

            if (strlen($payload) & 1) {
                $body .= "\0";
            }
        }

        return 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body;
    }

    /**
     * Extract ALPH/VP8/VP8L sub-chunks from a static WEBP file
     *
     * @param string $bytes Static WEBP binary data
     * @param bool $hasAlpha Set to true when an ALPH chunk is present
     * @return string|null Chunk sequence or null on failure
     */
    private static function extractImageChunks(
        string $bytes,
        bool &$hasAlpha
    ): ?string {
        $length = strlen($bytes);

        if (
            $length < 20 ||
            substr($bytes, 0, 4) !== 'RIFF' ||
            substr($bytes, 8, 4) !== 'WEBP'
        ) {
            return null;
        }

        $offset = 12;
        $chunks = '';
        $hasImage = false;

        while ($offset + 8 <= $length) {
            $chunkType = substr($bytes, $offset, 4);
            $chunkSize = unpack('V', substr($bytes, $offset + 4, 4))[1];

            if ($offset + 8 + $chunkSize > $length) {
                return null;
            }

            if (in_array($chunkType, ['ALPH', 'VP8 ', 'VP8L'], true)) {
                $chunks .= $chunkType
                    . pack('V', $chunkSize)
                    . substr($bytes, $offset + 8, $chunkSize);

                if ($chunkSize & 1) {
                    $chunks .= "\0";
                }

                if ($chunkType === 'ALPH') {
                    $hasAlpha = true;
                } else {
                    $hasImage = true;
                }
            }

            $offset += 8 + $chunkSize + ($chunkSize & 1);
        }

        return $hasImage ? $chunks : null;
    }

    /**
     * Allocate a transparent truecolor GD canvas
     *
     * @param int $width Canvas width
     * @param int $height Canvas height
     * @return GdImage
     */
    private static function createTransparentCanvas(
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

        return $canvas;
    }

    /**
     * Parse an animated WEBP container.
     *
     * @param string $bytes WEBP binary data
     * @return array|null Canvas size, loop count and frames or null on failure
     */
    public static function parse(string $bytes): ?array
    {
        if (
            strlen($bytes) < 16 ||
            substr($bytes, 0, 4) !== 'RIFF' ||
            substr($bytes, 8, 4) !== 'WEBP'
        ) {
            return null;
        }

        $offset = 12;
        $length = strlen($bytes);
        $width = $height = 0;
        $loop = 0;
        $frames = [];

        while ($offset + 8 <= $length) {
            $chunkType = substr($bytes, $offset, 4);
            $chunkSize = unpack('V', substr($bytes, $offset + 4, 4))[1];

            if ($offset + 8 + $chunkSize > $length) {
                return null;
            }

            $payload = substr($bytes, $offset + 8, $chunkSize);
            $offset += 8 + $chunkSize + ($chunkSize & 1);

            if ($chunkType === 'VP8X' && strlen($payload) >= 10) {
                $width = self::readUint24($payload, 4) + 1;
                $height = self::readUint24($payload, 7) + 1;
            } elseif ($chunkType === 'ANIM' && strlen($payload) >= 6) {
                $loop = unpack('v', substr($payload, 4, 2))[1];
            } elseif ($chunkType === 'ANMF') {
                $frame = self::parseFrame($payload);

                if ($frame === null) {
                    return null;
                }

                $frames[] = $frame;
            }
        }

        if ($width < 1 || $height < 1 || empty($frames)) {
            return null;
        }

        return [
            'width' => $width,
            'height' => $height,
            'loop' => $loop,
            'frames' => $frames,
        ];
    }

    /**
     * Decode a frame into a truecolor GD image with alpha
     *
     * @param array $frame Frame from parse()
     * @return GdImage|null
     */
    public static function decodeFrame(array $frame): ?GdImage
    {
        $imageData = $frame['data'] ?? null;

        if (!is_string($imageData) || $imageData === '') {
            return null;
        }

        $image = @imagecreatefromstring($imageData);

        return $image instanceof GdImage ? $image : null;
    }

    /**
     * Parse one ANMF chunk payload
     *
     * @param string $payload Raw ANMF chunk payload
     * @return array|null Frame geometry, timing and image data
     */
    private static function parseFrame(string $payload): ?array
    {
        if (strlen($payload) < 16) {
            return null;
        }

        // ANMF stores frame X/Y divided by two per WEBP spec
        $left = self::readUint24($payload, 0) * 2;
        $top = self::readUint24($payload, 3) * 2;
        $width = self::readUint24($payload, 6) + 1;
        $height = self::readUint24($payload, 9) + 1;
        $duration = self::readUint24($payload, 12);
        $flags = ord($payload[15]);
        $frameData = self::buildFrameData(
            substr($payload, 16),
            $width,
            $height
        );

        if ($frameData === null) {
            return null;
        }

        return [
            'left' => $left,
            'top' => $top,
            'width' => $width,
            'height' => $height,
            'blending' => ($flags >> 1) & 1,
            'disposal' => $flags & 1,
            'delay' => (int) round($duration / 10),
            'data' => $frameData,
        ];
    }

    /**
     * Re-wrap ANMF sub-chunks into a decodable single-frame WEBP
     *
     * @param string $chunks ANMF sub-chunks
     * @param int $width Frame width
     * @param int $height Frame height
     * @return string|null
     */
    private static function buildFrameData(
        string $chunks,
        int $width,
        int $height
    ): ?string {
        $offset = 0;
        $length = strlen($chunks);
        $alphaData = null;
        $imageChunk = null;

        while ($offset + 8 <= $length) {
            $chunkType = substr($chunks, $offset, 4);
            $chunkSize = unpack('V', substr($chunks, $offset + 4, 4))[1];

            if (
                !in_array($chunkType, ['ALPH', 'VP8 ', 'VP8L'], true) ||
                $offset + 8 + $chunkSize > $length
            ) {
                return null;
            }

            $payload = substr($chunks, $offset + 8, $chunkSize);

            if ($chunkType === 'ALPH') {
                $alphaData = $payload;
            } else {
                $imageChunk = $chunkType . pack('V', $chunkSize) . $payload
                    . ($chunkSize & 1 ? "\0" : '');
                break;
            }

            $offset += 8 + $chunkSize + ($chunkSize & 1);
        }

        if ($imageChunk === null) {
            return null;
        }

        if ($alphaData !== null) {
            $vp8xChunk = 'VP8X' . pack('V', 10)
                . chr(0x10) . "\0\0\0"
                . self::writeUint24($width - 1)
                . self::writeUint24($height - 1);
            $body = $vp8xChunk
                . 'ALPH' . pack('V', strlen($alphaData)) . $alphaData
                . (strlen($alphaData) & 1 ? "\0" : '')
                . $imageChunk;
        } else {
            $body = $imageChunk;
        }

        return 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body;
    }

    /**
     * Read a 24-bit little-endian unsigned integer
     *
     * @param string $bytes Source bytes
     * @param int $offset Byte offset
     * @return int
     */
    private static function readUint24(string $bytes, int $offset): int
    {
        return ord($bytes[$offset])
            | (ord($bytes[$offset + 1]) << 8)
            | (ord($bytes[$offset + 2]) << 16);
    }

    /**
     * Write a 24-bit little-endian unsigned integer
     *
     * @param int $value Integer value
     * @return string
     */
    private static function writeUint24(int $value): string
    {
        return chr($value & 0xFF)
            . chr(($value >> 8) & 0xFF)
            . chr(($value >> 16) & 0xFF);
    }
}
