<?php

namespace Cleup\Pixie;

use Cleup\Pixie\Interfaces\DriverInterface;
use Cleup\Pixie\Exceptions\ImageException;
use Cleup\Pixie\Optimizers\Gifsicle;

abstract class Driver implements DriverInterface
{
    /**
     * @var int|null Image width in pixels
     */
    private ?int $width = null;

    /**
     * @var int|null Image height in pixels
     */
    private ?int $height = null;

    /**
     * @var string|null MIME type of the image (e.g., 'image/jpeg', 'image/png')
     */
    private ?string $mimeType = null;

    /**
     * @var bool Whether the image is animated
     */
    private bool $isAnimated = false;

    /**
     * @var bool Allow upscaling of images when resizing
     */
    private bool $upscale = false;

    /**
     * @var bool Whether Gifsicle is available for GIF optimization
     */
    private bool $isGifsicle = false;

    /**
     * @var Gifsicle|null Gifsicle instance for GIF manipulation
     */
    private ?Gifsicle $gifsicle = null;

    /**
     * @var string File extension (e.g., 'jpg', 'png', 'gif')
     */
    private string $extension = '';

    /**
     * @var string File path
     */
    private string $path = '';

    /**
     * Constructor
     *
     * Detects gifsicle availability once so the capability is known
     * before any save operation.
     */
    public function __construct()
    {
        if ($this->checkGifsicleAvailability()) {
            try {
                $this->gifsicle = new Gifsicle();
            } catch (\RuntimeException $e) {
                $this->gifsicle = null;
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function upscale(bool $enabled = false): self
    {
        $this->upscale = $enabled;
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function isUpscale(): bool
    {
        return $this->upscale;
    }

    /**
     * {@inheritdoc}
     */
    public function useGifsicle(bool $enabled = true): self
    {
        $this->isGifsicle = $enabled;
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function setGifsicleLossy(int $value): self
    {
        if ($this->gifsicle !== null) {
            $this->gifsicle->setLossy(max(0, $value));
        }

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getGifsicleLossy(): int
    {
        return $this->gifsicle?->getLossy() ?? 0;
    }

    /**
     * {@inheritdoc}
     */
    public function isEnabledGifsicle(): bool
    {
        return $this->isGifsicle;
    }

    /**
     * {@inheritdoc}
     */
    public function isAvailableGifsicle(): bool
    {
        return $this->gifsicle !== null &&
            $this->gifsicle->isInstalled();
    }

    /**
     * {@inheritdoc}
     */
    public function setGifsiclePath(string $path): bool
    {
        try {
            $this->gifsicle = new Gifsicle(
                null,
                null,
                $path
            );

            return true;
        } catch (\RuntimeException $e) {
            $this->gifsicle = null;

            return false;
        }
    }

    /**
     * Check if gifsicle is available without throwing
     *
     * @return bool
     */
    protected function checkGifsicleAvailability(): bool
    {
        try {
            return (new Gifsicle())->isInstalled();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getGifsicle(): ?Gifsicle
    {
        return $this->gifsicle;
    }

    /**
     * Optimize GIF using gifsicle if available
     *
     * @param string $inputFile Input file path
     * @param string $outputFile Output file path
     * @param int|null $quality Quality level
     * @return bool
     */
    protected function optimizeGifWithGifsicle(
        string $inputFile,
        string $outputFile,
        ?int $quality = null
    ): bool {
        if (!$this->gifsicle) {
            return false;
        }

        $quality = $this->normalizeQuality($quality, 'gif');

        return $this->gifsicle->optimizeWithQuality(
            $inputFile,
            $outputFile,
            $quality
        );
    }

    /**
     * Save GIF using optimal method
     *
     * @param string $path Output file path
     * @param int|null $quality Quality level
     * @return bool
     */
    protected function saveGifOptimally(
        string $path,
        ?int $quality = null
    ): bool {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $useGifsicle = $this->isGifsicle &&
            $this->gifsicle !== null &&
            $this->gifsicle->isInstalled();

        if (!$useGifsicle) {
            return $this->saveGifDirect($path, $quality);
        }

        $tempInput = tempnam(sys_get_temp_dir(), 'gif_input_');
        if (!$tempInput || !$this->saveGifDirect($tempInput, $quality)) {
            if ($tempInput && file_exists($tempInput)) {
                @unlink($tempInput);
            }

            return $this->saveGifDirect($path, $quality);
        }

        try {
            $result = $this->optimizeGifWithGifsicle(
                $tempInput,
                $path,
                $quality
            );
        } catch (\Exception $e) {
            $result = false;
        }

        if (file_exists($tempInput)) {
            @unlink($tempInput);
        }

        return $result ?: $this->saveGifDirect($path, $quality);
    }

    /**
     * Direct GIF save without gifsicle
     *
     * @param string $path Output file path
     * @param int|null $quality Quality level
     * @return bool
     */
    abstract protected function saveGifDirect(
        string $path,
        ?int $quality = null
    ): bool;

    /**
     * {@inheritdoc}
     */
    public function getWidth(): int
    {
        return $this->width ?? 0;
    }

    /**
     * Sets the width of the image.
     *
     * @param int $width The desired width in pixels
     * @return self
     */
    protected function setWidth(int $width): self
    {
        $this->width = $width;
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getHeight(): int
    {
        return $this->height ?? 0;
    }

    /**
     * Sets the height of the image.
     *
     * @param int $height The desired height in pixels
     * @return self 
     */
    protected function setHeight(int $height): self
    {
        $this->height = $height;
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getMimeType(): string
    {
        return $this->mimeType ?:
            $this->getMimeTypeFromType(
                $this->getExtension()
            );
    }

    /**
     * Set image MIME type
     * 
     * @param string $mimeType MIME type
     * @return self
     */
    protected function setMimeType(string $mimeType): self
    {
        $this->mimeType = $mimeType;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function isAnimated(): bool
    {
        return $this->isAnimated;
    }

    /**
     * Set animated status
     * 
     * @param bool $isAnimated
     * @return self
     */
    public function setIsAnimated(bool $isAnimated = true): self
    {
        $this->isAnimated = $isAnimated;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Set image path
     * 
     * @param string $path Image file path
     * @return self
     */
    protected function setPath(string $path): self
    {
        $this->path = $path;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getExtension(): string
    {
        return $this->extension;
    }

    /**
     * Set prepared image extension
     * 
     * @param string $extension Image extension
     * @return self
     */
    protected function setExtension(string $extension): self
    {
        $this->extension = $extension;

        return $this;
    }

    /**
     * Calculate position coordinates
     *
     * @param string $position Position name
     * @param int $canvasWidth Canvas width
     * @param int $canvasHeight Canvas height
     * @param int $objectWidth Object width
     * @param int $objectHeight Object height
     * @param int $offsetX Horizontal offset
     * @param int $offsetY Vertical offset
     * @return array{0: int, 1: int} X and Y coordinates
     */
    protected function calculatePosition(
        string $position,
        int $canvasWidth,
        int $canvasHeight,
        int $objectWidth = 0,
        int $objectHeight = 0,
        int $offsetX = 0,
        int $offsetY = 0
    ): array {
        $centerX = (int) round(($canvasWidth - $objectWidth) / 2);
        $centerY = (int) round(($canvasHeight - $objectHeight) / 2);

        switch ($position) {
            case 'top-left':
                return [$offsetX, $offsetY];
            case 'top':
                return [$centerX, $offsetY];
            case 'top-right':
                return [
                    $canvasWidth - $objectWidth - $offsetX,
                    $offsetY
                ];
            case 'left':
                return [$offsetX, $centerY];
            case 'center':
                return [$centerX, $centerY];
            case 'right':
                return [
                    $canvasWidth - $objectWidth - $offsetX,
                    $centerY
                ];
            case 'bottom-left':
                return [
                    $offsetX,
                    $canvasHeight - $objectHeight - $offsetY
                ];
            case 'bottom':
                return [
                    $centerX,
                    $canvasHeight - $objectHeight - $offsetY
                ];
            case 'bottom-right':
                return [
                    $canvasWidth - $objectWidth - $offsetX,
                    $canvasHeight - $objectHeight - $offsetY
                ];
            default:
                return [0, 0];
        }
    }

    /**
     * Get MIME type from file using finfo
     *
     * @param string $path File path
     * @return string
     * @throws ImageException When file not found or unsupported format
     */
    protected function getMimeTypeFromFile(string $path): string
    {
        if (!file_exists($path)) {
            throw ImageException::fileNotFound($path);
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $path);

        if (!$mimeType || !$this->isSupportedMimeType($mimeType)) {
            throw ImageException::unsupportedFormat($mimeType);
        }

        return $mimeType;
    }

    /**
     * Get MIME type from string data
     *
     * @param string $data Image data
     * @return string
     * @throws ImageException When unsupported format
     */
    protected function getMimeTypeFromString(string $data): string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_buffer($finfo, $data);

        if (!$mimeType || !$this->isSupportedMimeType($mimeType)) {
            throw ImageException::unsupportedFormat($mimeType);
        }

        return $mimeType;
    }

    /**
     * Get image extension from MIME type
     *
     * @param string $mimeType MIME type
     * @return string
     * @throws ImageException When unsupported format
     */
    protected function getExtensionFromMimeType(string $mimeType): string
    {
        $mimeToType = [
            'image/jpeg' => 'jpeg',
            'image/jpg' => 'jpeg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/bmp' => 'bmp',
            'image/x-ms-bmp' => 'bmp',
        ];

        if (empty($mimeToType[$mimeType]))
            throw ImageException::unsupportedFormat($mimeType);

        return $mimeToType[$mimeType];
    }

    /**
     * Get MIME type from image type
     *
     * @param string $type Image type
     * @return string
     */
    protected function getMimeTypeFromType(string $type): string
    {
        $typeToMime = [
            'jpeg' => 'image/jpeg',
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
        ];

        return $typeToMime[$type] ?? 'image/jpeg';
    }

    /**
     * Check if MIME type is supported
     *
     * @param string $mimeType MIME type to check
     * @return bool
     */
    protected function isSupportedMimeType(string $mimeType): bool
    {
        $supportedMimeTypes = [
            'image/jpeg',
            'image/jpg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/bmp',
            'image/x-ms-bmp',
        ];

        return in_array($mimeType, $supportedMimeTypes);
    }

    /**
     * Resolve output format from explicit format, output path extension
     * and the loaded image extension.
     *
     * Unknown path extensions (for example ".tmp") must not override the
     * source format, otherwise atomic-write temp files fail to save.
     *
     * @param string|null $format Explicit output format
     * @param string $path Output file path
     * @param string $fallback Loaded image extension
     * @return string Lowercase image format
     */
    protected function resolveOutputFormat(
        ?string $format,
        string $path,
        string $fallback
    ): string {
        if ($format !== null && trim($format) !== '') {
            return strtolower(ltrim(trim($format), '.'));
        }

        $extension = strtolower(
            ltrim((string) pathinfo($path, PATHINFO_EXTENSION), '.')
        );
        $supported = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

        if (in_array($extension, $supported, true)) {
            return $extension;
        }

        return strtolower($fallback);
    }

    /**
     * Normalize quality value with optimized defaults
     *
     * @param int|null $quality Quality value
     * @param string $format Image format
     * @return int
     */
    protected function normalizeQuality(
        ?int $quality,
        string $format
    ): int {
        if ($quality === null) {
            return match ($format) {
                'png' => 85,
                'gif' => 80,
                default => 85
            };
        }

        return max(0, min(100, $quality));
    }

    /**
     * Convert hex color to RGB
     *
     * @param string $hex Hex color code
     * @return array
     */
    protected function hexToRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] .
                $hex[0] .
                $hex[1] .
                $hex[1] .
                $hex[2] .
                $hex[2];
        }

        return [
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2))
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function calculateRealColors(
        ?int $quality = 95,
        int $max = 256
    ): int {
        $quality = $quality ?? 95;
        $quality = max(1, min(100, $quality));

        $colors = (int) round($max * ($quality / 100) ** 2);

        return max(2, min($max, $colors));
    }

    /**
     * GIF palette budget: the absolute quadratic budget capped by a
     * share of the actual source colors, but never below a palette
     * size that keeps the frame rendering decent — the output size is
     * controlled by the lossy frame tolerance instead
     *
     * @param int $quality Quality level
     * @param int $sourceColors Colors actually present in the source
     * @return int
     */
    protected function calculateGifBudget(int $quality, int $sourceColors): int
    {
        $absolute = $this->calculateRealColors($quality, 256);

        if ($quality >= 95 || $sourceColors < 2) {
            return $absolute;
        }

        $budget = max(
            2,
            min($absolute, (int) floor($sourceColors * $quality / 100))
        );

        $floor = $sourceColors >= 128
            ? ($quality < 50 ? 64 : 128)
            : min($sourceColors, 128);

        return max(min($floor, 256), $budget);
    }

    /**
     * Create temporary file path
     *
     * @return string
     */
    protected function createTempFilePath(): string
    {
        return tempnam(sys_get_temp_dir(), 'gif-temp-');
    }

    /**
     * Get temporary file content and optionally delete file
     *
     * @param string $path File path
     * @param bool $deleteAfter Delete file after reading
     * @return string
     */
    protected function getTempFile(
        string $path,
        bool $deleteAfter = true
    ): string {
        $data = is_file($path) ? file_get_contents($path) : '';

        if ($deleteAfter) {
            @unlink($path);
        }

        return $data === false ? '' : $data;
    }

    /**
     * Check whether WEBP binary data is animated
     *
     * @param string $bytes WEBP binary data
     * @return bool
     */
    protected function isAnimatedWebp(string $bytes): bool
    {
        $length = strlen($bytes);

        if (
            $length < 20 ||
            substr($bytes, 0, 4) !== 'RIFF' ||
            substr($bytes, 8, 4) !== 'WEBP'
        ) {
            return false;
        }

        $offset = 12;

        while ($offset + 8 <= $length) {
            $chunkType = substr($bytes, $offset, 4);
            $chunkSize = unpack(
                'V',
                substr($bytes, $offset + 4, 4)
            )[1];

            if ($chunkType === 'ANIM') {
                return true;
            }

            $offset += 8 + $chunkSize + ($chunkSize & 1);
        }

        return false;
    }
}
