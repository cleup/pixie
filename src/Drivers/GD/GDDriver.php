<?php

namespace Cleup\Pixie\Drivers\GD;

use Cleup\Pixie\Driver;
use Cleup\Pixie\Exceptions\ImageException;
use Cleup\Pixie\Optimizers\NativeGifOptimizer;
use Cleup\Pixie\Formats\AnimatedGif;
use Cleup\Pixie\Formats\AnimatedWebp;
use GdImage;

class GDDriver extends Driver
{
    /** 
     * @var ?GdImage Main GD image resource
     */
    private ?GdImage $image = null;

    /**
     * @var array Individual frames for animated GIFs
     */
    private array $frames = [];

    /**
     * @var array GIF-specific metadata and frame data
     */
    private array $gif = [];

    /**
     * @var bool Whether frames were modified by an image operation
     */
    private bool $gifModified = false;

    /**
     * @var bool Whether all frames have been composited
     */
    private bool $gifComposited = false;

    /**
     * @var bool Whether the loaded image actually contains transparency
     */
    private bool $hasAlphaPixels = true;

    /**
     * @var array{source: string} Animated WEBP source metadata
     */
    private array $webp = [];

    /**
     * {@inheritdoc}
     */
    public function loadFromPath(string $path): void
    {
        if (!file_exists($path)) {
            throw ImageException::fileNotFound($path);
        }

        $this->resetState();

        $mimeType = $this->getMimeTypeFromFile($path);
        $extension = $this->getExtensionFromMimeType($mimeType);

        $this->setPath($path);
        $this->setMimeType($mimeType);
        $this->setExtension($extension);

        $sourceBytes = null;

        if ($extension === 'webp' || $extension === 'gif') {
            $sourceBytes = (string) file_get_contents($path);
        }

        if (
            $extension === 'webp' &&
            $this->isAnimatedWebp($sourceBytes)
        ) {
            $this->loadAnimatedWebp($sourceBytes);
            return;
        }

        $imageResource = null;

        switch ($extension) {
            case 'gif':
                $gifBytes = $sourceBytes ?? '';
                $parsedGif = AnimatedGif::parse($gifBytes);

                if (
                    $parsedGif !== null &&
                    count($parsedGif['frames']) > 1
                ) {
                    $this->loadAnimatedGif($parsedGif, $gifBytes);
                    return;
                }

                $imageResource = imagecreatefromgif($path);
                break;
            case 'jpeg':
            case 'jpg':
                $imageResource = imagecreatefromjpeg($path);
                break;
            case 'png':
                $imageResource = imagecreatefrompng($path);
                $this->hasAlphaPixels = $this->detectPngAlphaFromPath($path);
                break;
            case 'webp':
                $imageResource = @imagecreatefromwebp($path);
                break;
            case 'bmp':
                $imageResource = imagecreatefrombmp($path);
                break;
            default:
                throw ImageException::unsupportedFormat($extension);
        }

        if (!$imageResource || !($imageResource instanceof \GdImage)) {
            if (empty($this->getPath())) {
                throw ImageException::invalidInput();
            } else {
                throw ImageException::invalidImage(
                    $this->getPath()
                );
            }
        }

        $this->image = $imageResource;

        if ($extension === 'gif' && $sourceBytes !== null) {
            $this->gif = ['source' => $sourceBytes];
        }

        $this->setWidth(
            imagesx($this->image)
        );

        $this->setHeight(
            imagesy($this->image)
        );

        $this->preserveTransparency();
    }

    /**
     * Reset per-load state so an instance can be reused for another image
     */
    private function resetState(): void
    {
        $this->image = null;
        $this->frames = [];
        $this->gif = [];
        $this->webp = [];
        $this->gifModified = false;
        $this->gifComposited = false;
        $this->hasAlphaPixels = true;
        $this->setIsAnimated(false);
        $this->setPath('');
        $this->setWidth(0);
        $this->setHeight(0);
        $this->setMimeType('');
        $this->setExtension('');
    }

    /**
     * Store animated GIF metadata.
     *
     * @param array $parsed Parsed GIF structure from AnimatedGif::parse()
     * @param string $sourceBytes Original GIF binary data
     */
    private function loadAnimatedGif(
        array $parsed,
        string $sourceBytes
    ): void {
        $this->frames = [];
        $this->gif = [
            'delays' => [],
            'rects' => [],
            'frames' => [],
            'globalColorTable' => $parsed['globalColorTable'],
            'source' => $sourceBytes,
            'loop' => $parsed['loop'],
        ];
        $this->gifModified = false;
        $this->gifComposited = false;

        foreach ($parsed['frames'] as $frame) {
            $this->gif['delays'][] = $frame['delay'];
            $this->gif['frames'][] = $frame;
            $this->gif['rects'][] = [
                'left' => $frame['left'],
                'top' => $frame['top'],
                'width' => $frame['width'],
                'height' => $frame['height'],
                'disposal' => $frame['disposal'],
            ];
        }

        $this->setWidth($parsed['width']);
        $this->setHeight($parsed['height']);
        $this->setIsAnimated(true);

        $this->compositeGifFrames(1);
    }

    /**
     * Load an animated WEBP and composite its frames.
     *
     * @param string $sourceBytes Original WEBP binary data
     */
    private function loadAnimatedWebp(string $sourceBytes): void
    {
        $parsed = AnimatedWebp::parse($sourceBytes);

        if ($parsed === null) {
            throw ImageException::invalidImage(
                $this->getPath()
            );
        }

        $this->frames = [];
        $this->webp = ['source' => $sourceBytes];
        $this->gif = [
            'delays' => [],
            'rects' => [],
            'frames' => [],
            'globalColorTable' => null,
            'source' => null,
            'loop' => $parsed['loop'],
        ];
        $this->gifModified = false;
        $this->gifComposited = true;

        $width = $parsed['width'];
        $height = $parsed['height'];
        $canvas = $this->createTransparentCanvas($width, $height);

        foreach ($parsed['frames'] as $frame) {
            $frameImage = AnimatedWebp::decodeFrame($frame);

            if ($frameImage === null) {
                continue;
            }

            $this->gif['delays'][] = $frame['delay'];

            if ($frame['blending'] === 1) {
                imagealphablending($canvas, false);
                imagefilledrectangle(
                    $canvas,
                    $frame['left'],
                    $frame['top'],
                    $frame['left'] + $frame['width'] - 1,
                    $frame['top'] + $frame['height'] - 1,
                    imagecolorallocatealpha($canvas, 0, 0, 0, 127)
                );
            } else {
                imagealphablending($canvas, true);
            }

            imagecopy(
                $canvas,
                $frameImage,
                $frame['left'],
                $frame['top'],
                0,
                0,
                $frame['width'],
                $frame['height']
            );
            imagealphablending($canvas, true);
            if (PHP_VERSION_ID < 80500) {
                call_user_func('imagedestroy', $frameImage);
            }

            $this->frames[] = $this->snapshotFrame($canvas);

            if ($frame['disposal'] === 1) {
                imagealphablending($canvas, false);
                imagefilledrectangle(
                    $canvas,
                    $frame['left'],
                    $frame['top'],
                    $frame['left'] + $frame['width'] - 1,
                    $frame['top'] + $frame['height'] - 1,
                    imagecolorallocatealpha($canvas, 0, 0, 0, 127)
                );
                imagealphablending($canvas, true);
            }
        }

        if (PHP_VERSION_ID < 80500) {
            call_user_func('imagedestroy', $canvas);
        }

        if (empty($this->frames)) {
            throw ImageException::invalidImage(
                $this->getPath()
            );
        }

        $this->image = $this->frames[0];
        $this->setWidth($width);
        $this->setHeight($height);
        $this->setIsAnimated(true);
    }

    /**
     * Composite stored raw frames onto the canvas respecting
     * disposal methods, producing full-canvas snapshots.
     *
     * @param int $limit Maximum number of frames to composite
     */
    private function compositeGifFrames(int $limit = PHP_INT_MAX): void
    {
        $width = $this->getWidth();
        $height = $this->getHeight();

        if ($width < 1 || $height < 1 || empty($this->gif['frames'])) {
            return;
        }

        $canvas = $this->createTransparentCanvas($width, $height);
        $this->frames = [];

        foreach ($this->gif['frames'] as $i => $frame) {
            if ($i >= $limit) {
                break;
            }

            $this->frames[] = $this->drawRawFrame(
                $canvas,
                $frame,
                $this->gif['rects'][$i]
            );
        }

        if (PHP_VERSION_ID < 80500) {
            call_user_func('imagedestroy', $canvas);
        }

        if (!empty($this->frames)) {
            $this->image = $this->frames[0];
        }

        $this->gifComposited = $limit >= count($this->gif['frames']);
    }

    /**
     * Create a fully transparent truecolor canvas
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
     * Draw a raw GIF frame onto the canvas, snapshot the displayed
     * result and apply the frame disposal to the canvas afterwards.
     *
     * @param GdImage $canvas Compositing canvas
     * @param array $rawFrame Raw frame from AnimatedGif::parse()
     * @param array $rect Frame rectangle with disposal method
     * @return GdImage Full-canvas snapshot of the displayed frame
     */
    private function drawRawFrame(
        GdImage $canvas,
        array $rawFrame,
        array $rect
    ): GdImage {
        $restore = $rect['disposal'] === 3
            ? $this->snapshotFrame($canvas)
            : null;

        $frameImage = AnimatedGif::decodeFrame(
            $rawFrame,
            $this->gif['globalColorTable']
        );

        if ($frameImage !== null) {
            imagecopy(
                $canvas,
                $frameImage,
                $rect['left'],
                $rect['top'],
                0,
                0,
                $rect['width'],
                $rect['height']
            );

            if (PHP_VERSION_ID < 80500) {
                call_user_func('imagedestroy', $frameImage);
            }
        }

        $snapshot = $this->snapshotFrame($canvas);

        if ($rect['disposal'] === 2) {
            imagealphablending($canvas, false);
            imagefilledrectangle(
                $canvas,
                $rect['left'],
                $rect['top'],
                $rect['left'] + $rect['width'] - 1,
                $rect['top'] + $rect['height'] - 1,
                imagecolorallocatealpha($canvas, 0, 0, 0, 127)
            );
            imagealphablending($canvas, true);
        } elseif ($rect['disposal'] === 3 && $restore !== null) {
            imagealphablending($canvas, false);
            imagecopy(
                $canvas,
                $restore,
                0,
                0,
                0,
                0,
                imagesx($canvas),
                imagesy($canvas)
            );

            imagealphablending($canvas, true);

            if (PHP_VERSION_ID < 80500) {
                call_user_func('imagedestroy', $restore);
            }
        }

        return $snapshot;
    }

    /**
     * Copy a frame including its alpha channel
     *
     * @param GdImage $source Source image
     * @return GdImage
     */
    private function snapshotFrame(GdImage $source): GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $snapshot = imagecreatetruecolor($width, $height);

        imagealphablending($snapshot, false);
        imagesavealpha($snapshot, true);

        imagefill(
            $snapshot,
            0,
            0,
            imagecolorallocatealpha($snapshot, 0, 0, 0, 127)
        );

        imagealphablending($snapshot, true);

        imagecopy(
            $snapshot,
            $source,
            0,
            0,
            0,
            0,
            $width,
            $height
        );

        return $snapshot;
    }

    /**
     * Encode current frames into animated WEBP data.
     *
     * @param int|null $quality Quality level
     * @return string
     */
    private function encodeAnimatedWebp(?int $quality): string
    {
        if (
            $this->isAnimated() &&
            !$this->gifComposited &&
            !empty($this->gif['frames'])
        ) {
            $this->compositeGifFrames();
        }

        $frames = $this->frames;

        if (
            empty($frames) &&
            $this->image instanceof GdImage
        ) {
            $frames = [$this->image];
        }

        if (empty($frames)) {
            return '';
        }

        $delays = $this->gif['delays'] ?? [];

        return AnimatedWebp::encode(
            $frames,
            $delays,
            $this->gif['loop'] ?? null,
            $this->getWidth(),
            $this->getHeight(),
            $this->normalizeQuality($quality, 'webp')
        );
    }

    /**
     * Encode current frames into optimized animated GIF data.
     *
     * @param int|null $quality Quality level
     * @return string
     */
    private function encodeAnimatedGif(?int $quality): string
    {
        $quality = $this->normalizeQuality($quality, 'gif');

        $useRaw = !$this->gifModified && !empty($this->gif['frames']);
        $total = $useRaw
            ? count($this->gif['frames'])
            : count($this->frames);

        if ($total === 0) {
            return '';
        }

        $width = $this->getWidth();
        $height = $this->getHeight();

        if ($width < 1 || $height < 1) {
            return '';
        }

        $colors = $this->calculateRealColors($quality);
        $compositing = $useRaw
            ? $this->createTransparentCanvas($width, $height)
            : null;
        $snapshots = [];
        $delays = [];

        for ($i = 0; $i < $total; $i++) {
            if ($useRaw) {
                $snapshots[] = $this->drawRawFrame(
                    $compositing,
                    $this->gif['frames'][$i],
                    $this->gif['rects'][$i]
                );
            } else {
                $current = $this->frames[$i] ?? null;

                if (!$current instanceof GdImage) {
                    continue;
                }

                $snapshots[] = $current;
            }

            $delays[] = $this->gif['delays'][$i] ?? 0;
        }

        if ($compositing !== null) {
            if (PHP_VERSION_ID < 80500) {
                call_user_func('imagedestroy', $compositing);
            }
        }

        $source = $this->gif['source'] ?? null;
        $sourceSize = (!$this->gifModified && is_string($source))
            ? strlen($source)
            : null;

        return (new NativeGifOptimizer())->encodeFramesAdaptive(
            $snapshots,
            $delays,
            $this->gif['loop'] ?? null,
            $width,
            $height,
            $colors,
            $quality,
            $sourceSize
        );
    }

    /**
     * Save an animated GIF.
     *
     * @param string $path Output file path
     * @param int|null $quality Quality level
     * @return bool
     */
    private function saveAnimatedGif(
        string $path,
        ?int $quality = null
    ): bool {
        $quality = $this->normalizeQuality($quality, 'gif');
        $data = $this->encodeAnimatedGif($quality);

        if ($data === '') {
            return false;
        }

        $data = $this->gifNeverLarger($data);

        if (
            $this->isEnabledGifsicle() &&
            $this->isAvailableGifsicle()
        ) {
            $data = $this->optimizeGifData($data, $quality) ?? $data;
        }

        return $this->writeGifData($path, $data);
    }

    /**
     * A re-encoded untouched GIF must never be larger than its source
     */
    private function gifNeverLarger(string $data): string
    {
        $source = $this->gif['source'] ?? null;

        if (
            !$this->gifModified &&
            is_string($source) &&
            strlen($data) >= strlen($source)
        ) {
            return $source;
        }

        return $data;
    }

    /**
     * Run gifsicle optimization over GIF binary data
     *
     * @param string $data GIF binary data
     * @param int|null $quality Quality level
     * @return string|null Optimized data or null on failure
     */
    private function optimizeGifData(
        string $data,
        ?int $quality
    ): ?string {
        $tempIn = $this->createTempFilePath();
        file_put_contents($tempIn, $data);
        $tempOut = $tempIn . '.opt';

        try {
            $optimized = $this->getGifsicle()->optimizeWithQuality(
                $tempIn,
                $tempOut,
                $this->normalizeQuality($quality, 'gif')
            );

            if ($optimized && is_file($tempOut) && filesize($tempOut) > 0) {
                return (string) file_get_contents($tempOut);
            }
        } catch (\Exception $e) {
        } finally {
            @unlink($tempIn);
            @unlink($tempOut);
        }

        return null;
    }

    /**
     * Write GIF binary data to file, creating the directory if needed
     *
     * @param string $path Output file path
     * @param string $data GIF binary data
     * @return bool
     */
    private function writeGifData(
        string $path,
        string $data
    ): bool {
        $dir = dirname($path);

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return file_put_contents($path, $data) !== false;
    }

    /**
     * {@inheritdoc}
     */
    public function loadFromString(string $data): void
    {
        $tempFile = $this->createTempFilePath();
        file_put_contents($tempFile, $data);

        try {
            $this->loadFromPath($tempFile);

            $this->setPath('');
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function save(
        string $path,
        ?int $quality = null,
        ?string $format = null
    ): bool {
        if (!$this->image instanceof GdImage) {
            throw $this->getPath() === ''
                ? ImageException::invalidInput()
                : ImageException::invalidImage($this->getPath());
        }

        $format = $this->resolveOutputFormat(
            $format,
            $path,
            $this->getExtension()
        );

        $dir = dirname($path);

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if ($format === 'webp' && $this->isAnimated()) {
            if (
                $quality === null &&
                !$this->gifModified &&
                !empty($this->webp['source'])
            ) {
                return file_put_contents($path, $this->webp['source']) !== false;
            }

            $data = $this->encodeAnimatedWebp($quality);

            if ($data === '') {
                throw ImageException::operationFailed('save');
            }

            return file_put_contents($path, $data) !== false;
        }

        if ($format === 'gif') {
            if (
                $this->isAnimated() &&
                (!empty($this->gif['frames']) || count($this->frames) > 1)
            ) {
                return $this->saveAnimatedGif($path, $quality);
            }

            return $this->saveOptimizedGifSingle($path, $quality);
        }

        return $this->saveImage(
            $path,
            $quality,
            $format
        );
    }

    /**
     * Optimize frame with quality settings
     * 
     * @param GdImage $frame GD image resource
     * @param int|null $quality Quality level
     * @return GdImage Optimized frame
     */
    private function optimizeFrameWithQuality(
        GdImage $frame,
        ?int $quality
    ): GdImage {
        $trueColor = AnimatedGif::toTrueColor($frame);
        $sourceColors = self::countFrameColors($trueColor);
        $colorCount = $this->calculateGifBudget(
            $quality ?? 95,
            $sourceColors
        );

        $palette = AnimatedGif::frameToPalette($trueColor, $colorCount);

        if ($trueColor !== $frame) {
            if (PHP_VERSION_ID < 80500) {
                call_user_func('imagedestroy', $trueColor);
            }
        }

        return $palette;
    }

    /**
     * Count unique opaque colors in a truecolor frame
     */
    private static function countFrameColors(GdImage $frame): int
    {
        $colors = [];

        for ($y = 0; $y < imagesy($frame); $y++) {
            for ($x = 0; $x < imagesx($frame); $x++) {
                $color = imagecolorat($frame, $x, $y);

                if ((($color >> 24) & 0x7F) >= 120) {
                    continue;
                }

                $colors[$color & 0xFFFFFF] = true;
            }
        }

        return count($colors);
    }

    /**
     * Save optimized single GIF
     * 
     * @param string $path Output file path
     * @param int|null $quality Quality level
     * @return bool
     */
    private function saveOptimizedGifSingle(
        string $path,
        ?int $quality = null
    ): bool {
        if (!$this->image instanceof GdImage) {
            throw ImageException::invalidImage($this->getPath());
        }

        $quality = $this->normalizeQuality($quality, 'gif');

        $optimized = $this->optimizeFrameWithQuality($this->image, $quality);
        $tempFile = $this->createTempFilePath();
        $written = imagegif($optimized, $tempFile);
        if (PHP_VERSION_ID < 80500) {
            call_user_func('imagedestroy', $optimized);
        }

        if (!$written) {
            @unlink($tempFile);

            return false;
        }

        $outputData = (string) file_get_contents($tempFile);

        if ($this->isEnabledGifsicle() && $this->getGifsicle()) {
            $optimized = $this->optimizeGifData($outputData, $quality);

            if ($optimized !== null) {
                $outputData = $optimized;
                @unlink($tempFile);

                return $this->writeGifData($path, $outputData);
            }
        }

        $outputData = $this->gifNeverLarger($outputData);

        @unlink($tempFile);

        return $this->writeGifData($path, $outputData);
    }

    /**
     * Save single image
     * 
     * @param string $path Output file path
     * @param int|null $quality Quality level
     * @param string $format Image format
     * @return bool
     */
    private function saveImage(
        string $path,
        ?int $quality,
        string $format
    ): bool {
        $quality = $this->normalizeQuality($quality, $format);
        $this->preserveTransparency();

        switch ($format) {
            case 'jpg':
            case 'jpeg':
                return imagejpeg(
                    $this->image,
                    $path,
                    $quality
                );
            case 'png':
                $this->applyPngQuality($quality);

                return imagepng($this->image, $path, 9);
            case 'gif':
                return $this->saveOptimizedGifSingle($path, $quality);
            case 'webp':
                return imagewebp(
                    $this->image,
                    $path,
                    $quality
                );
            case 'bmp':
                return imagebmp(
                    $this->image,
                    $path
                );
            default:
                throw ImageException::unsupportedFormat($format);
        }
    }

    /**
     * Direct GIF save without gifsicle
     * 
     * @param string $path Output file path
     * @param int|null $quality Quality level
     * @return bool
     */
    protected function saveGifDirect(string $path, ?int $quality = null): bool
    {
        return $this->saveOptimizedGifSingle($path, $quality);
    }

    /**
     * {@inheritdoc}
     */
    public function getString(
        ?string $format = null,
        ?int $quality = null
    ): string {
        if (!$this->image instanceof GdImage) {
            throw $this->getPath() === ''
                ? ImageException::invalidInput()
                : ImageException::invalidImage($this->getPath());
        }

        $format = strtolower($format ?: $this->getExtension());

        if ($format === 'webp' && $this->isAnimated()) {
            if (
                $quality === null &&
                !$this->gifModified &&
                !empty($this->webp['source'])
            ) {
                return $this->webp['source'];
            }

            $data = $this->encodeAnimatedWebp($quality);

            if ($data === '') {
                throw ImageException::operationFailed('get string');
            }

            return $data;
        }

        if ($format === 'gif') {
            if (
                $this->isAnimated() &&
                (!empty($this->gif['frames']) || count($this->frames) > 1)
            ) {
                $data = $this->encodeAnimatedGif($quality);

                if ($data !== '') {
                    $data = $this->gifNeverLarger($data);

                    if (
                        $data !== '' &&
                        $this->isEnabledGifsicle() &&
                        $this->isAvailableGifsicle()
                    ) {
                        $data = $this->optimizeGifData($data, $quality) ?? $data;
                    }
                }

                if ($data !== '') {
                    return $data;
                }
            }

            $tempFile = $this->createTempFilePath();

            if ($this->saveOptimizedGifSingle($tempFile, $quality)) {
                return $this->gifNeverLarger($this->getTempFile($tempFile));
            }

            $quality = $this->normalizeQuality($quality, $format);

            $this->preserveTransparency();

            ob_start();
            imagegif($this->image, null);

            return ob_get_clean();
        }

        $quality = $this->normalizeQuality(
            $quality,
            $format
        );

        $this->preserveTransparency();

        ob_start();

        switch ($format) {
            case 'jpg':
            case 'jpeg':
                imagejpeg($this->image, null, $quality);
                break;
            case 'png':
                $this->applyPngQuality($quality);

                imagepng($this->image, null, 9);
                break;
            case 'webp':
                imagewebp($this->image, null, $quality);
                break;
            case 'bmp':
                imagebmp($this->image, null);
                break;
            default:
                throw ImageException::unsupportedFormat($format);
        }

        return ob_get_clean();
    }

    /**
     * {@inheritdoc}
     */
    public function getResource()
    {
        return $this->image;
    }

    /**
     * Apply operation to all frames
     * 
     * @param callable $operation Operation to apply
     */
    private function applyToAllFrames(callable $operation): void
    {
        if (!$this->image instanceof GdImage) {
            throw $this->getPath() === ''
                ? ImageException::invalidInput()
                : ImageException::invalidImage($this->getPath());
        }

        if (
            $this->isAnimated() &&
            !$this->gifComposited &&
            !empty($this->gif['frames'])
        ) {
            $this->compositeGifFrames();
        }

        $this->gifModified = true;

        if (!empty($this->frames)) {
            foreach ($this->frames as &$frame) {
                if (!$frame instanceof \GdImage) {
                    continue;
                }

                $previous = $frame;
                $operation($frame);

                if ($frame !== $previous) {
                    if (PHP_VERSION_ID < 80500) {
                        call_user_func('imagedestroy', $previous);
                    }
                }
            }

            unset($frame);

            if ($this->frames[0] instanceof GdImage) {
                $this->image = $this->frames[0];

                $this->setWidth(
                    imagesx($this->image)
                );

                $this->setHeight(
                    imagesy($this->image)
                );
            }
        } else {
            $operation($this->image);

            $this->setWidth(
                imagesx($this->image)
            );

            $this->setHeight(
                imagesy($this->image)
            );
        }
    }

    /**
     * {@inheritdoc}
     */
    public function resize(
        int $width,
        int $height,
        bool $preserveAspectRatio = true,
        bool $upscale = false
    ): void {
        $this->applyToAllFrames(function (&$frame) use (
            $width,
            $height,
            $preserveAspectRatio,
            $upscale
        ) {
            $this->applyResizeToFrame(
                $frame,
                $width,
                $height,
                $preserveAspectRatio,
                $upscale
            );
        });
    }

    /**
     * Apply resize to frame
     * 
     * @param GdImage $frame GD image resource
     * @param int $width Target width
     * @param int $height Target height
     * @param bool $preserveAspectRatio Whether to preserve aspect ratio
     * @param bool $upscale Whether to allow upscaling
     */
    private function applyResizeToFrame(
        &$frame,
        int $width,
        int $height,
        bool $preserveAspectRatio,
        bool $upscale
    ): void {
        $frameWidth = imagesx($frame);
        $frameHeight = imagesy($frame);

        if (!$upscale && !$this->isUpscale()) {
            $width = min($width, $frameWidth);
            $height = min($height, $frameHeight);
        }

        if ($preserveAspectRatio) {
            $ratio = min($width / $frameWidth, $height / $frameHeight);
            $newWidth = (int) round($frameWidth * $ratio);
            $newHeight = (int) round($frameHeight * $ratio);
        } else {
            $newWidth = $width;
            $newHeight = $height;
        }

        $newImage = imagecreatetruecolor($newWidth, $newHeight);
        $this->preserveTransparency($newImage);

        imagecopyresampled(
            $newImage,
            $frame,
            0,
            0,
            0,
            0,
            $newWidth,
            $newHeight,
            $frameWidth,
            $frameHeight
        );

        $frame = $newImage;
    }

    /**
     * Fit image to dimensions
     * 
     * @param int $width Target width
     * @param int $height Target height
     * @param bool $upscale Whether to allow upscaling
     */
    public function fit(
        int $width,
        int $height,
        bool $upscale = false
    ): void {
        $this->applyToAllFrames(function (&$frame) use (
            $width,
            $height,
            $upscale
        ) {
            $this->applyFitToFrame(
                $frame,
                $width,
                $height,
                $upscale
            );
        });
    }

    /**
     * Apply fit to frame
     * 
     * @param GdImage $frame GD image resource
     * @param int $width Target width
     * @param int $height Target height
     * @param bool $upscale Whether to allow upscaling
     */
    private function applyFitToFrame(
        &$frame,
        int $width,
        int $height,
        bool $upscale
    ): void {
        $frameWidth = imagesx($frame);
        $frameHeight = imagesy($frame);

        $ratio = $frameWidth / $frameHeight;
        $targetRatio = $width / $height;

        if ($ratio > $targetRatio) {
            $newHeight = $height;
            $newWidth = (int) round($height * $ratio);
        } else {
            $newWidth = $width;
            $newHeight = (int) round($width / $ratio);
        }

        if (!$upscale && !$this->isUpscale()) {
            $newWidth = min($newWidth, $frameWidth);
            $newHeight = min($newHeight, $frameHeight);
        }

        $this->applyResizeToFrame(
            $frame,
            $newWidth,
            $newHeight,
            false,
            $upscale
        );

        $frameWidth = imagesx($frame);
        $frameHeight = imagesy($frame);

        $x = (int) max(0, ($frameWidth - $width) / 2);
        $y = (int) max(0, ($frameHeight - $height) / 2);

        [$newWidth, $newHeight] =  $this->applyCropToFrame(
            $frame,
            $x,
            $y,
            $width,
            $height
        );

        $this->setWidth($newWidth);
        $this->setHeight($newHeight);
    }

    /**
     * {@inheritdoc}
     */
    public function resizeCanvas(
        int $width,
        int $height,
        string $position = 'center'
    ): void {
        $this->applyToAllFrames(function (&$frame) use (
            $width,
            $height,
            $position
        ) {
            $this->applyResizeCanvasToFrame(
                $frame,
                $width,
                $height,
                $position
            );
        });
    }

    /**
     * Apply resize canvas to frame
     * 
     * @param GdImage $frame GD image resource
     * @param int $width Canvas width
     * @param int $height Canvas height
     * @param string $position Position
     */
    private function applyResizeCanvasToFrame(
        &$frame,
        int $width,
        int $height,
        string $position
    ): void {
        $frameWidth = imagesx($frame);
        $frameHeight = imagesy($frame);

        $newImage = imagecreatetruecolor($width, $height);
        $this->preserveTransparency($newImage, true);

        list($x, $y) = $this->calculatePosition(
            $position,
            $width,
            $height,
            $frameWidth,
            $frameHeight
        );
        imagecopy(
            $newImage,
            $frame,
            $x,
            $y,
            0,
            0,
            $frameWidth,
            $frameHeight
        );
        $frame = $newImage;
    }

    /**
     * {@inheritdoc}
     */
    public function crop(
        int $x,
        int $y,
        int $width,
        int $height
    ): void {
        $newWidth = $width;
        $newHeight = $height;

        $this->applyToAllFrames(function (&$frame) use (
            $x,
            $y,
            $width,
            $height,
            &$newWidth,
            &$newHeight
        ) {
            $sizes = $this->applyCropToFrame(
                $frame,
                $x,
                $y,
                $width,
                $height
            );

            $newWidth = $sizes[0];
            $newHeight = $sizes[1];
        });

        $this->setWidth($newWidth);
        $this->setHeight($newHeight);
    }

    /**
     * Apply crop to frame
     * 
     * @param GdImage $frame GD image resource
     * @param int $x Start X coordinate
     * @param int $y Start Y coordinate
     * @param int $width Crop width
     * @param int $height Crop height
     * @return int[] New image dimensions as [width, height]
     */
    private function applyCropToFrame(
        &$frame,
        int $x,
        int $y,
        int $width,
        int $height
    ): array {
        $srcWidth = imagesx($frame);
        $srcHeight = imagesy($frame);
        $srcX = max(0, $x);
        $srcY = max(0, $y);
        $srcEndX = min($srcWidth, $x + $width);
        $srcEndY = min($srcHeight, $y + $height);
        $newWidth = max(0, $srcEndX - $srcX);
        $newHeight = max(0, $srcEndY - $srcY);

        if ($newWidth <= 0 || $newHeight <= 0) {
            $newWidth = 1;
            $newHeight = 1;
            $newImage = imagecreatetruecolor($newWidth, $newHeight);
            $transparent = imagecolorallocatealpha($newImage, 0, 0, 0, 127);

            imagefill($newImage, 0, 0, $transparent);
            imagesavealpha($newImage, true);
            $this->hasAlphaPixels = true;

            if ($this->getExtension() === 'gif') {
                imagetruecolortopalette($newImage, true, 256);
            }

            $frame = $newImage;
            return [$newWidth, $newHeight];
        }

        if (function_exists('imagecrop')) {
            $rect = [
                'x' => $srcX,
                'y' => $srcY,
                'width' => $newWidth,
                'height' => $newHeight
            ];

            $cropped = imagecrop($frame, $rect);

            if ($cropped !== false) {
                $frame = $cropped;
                return [$newWidth, $newHeight];
            }
        }

        $newImage = imagecreatetruecolor($newWidth, $newHeight);
        $transparentIndex = imagecolortransparent($frame);

        if ($transparentIndex >= 0 && $this->getExtension() === 'gif') {
            $transparentColor = imagecolorsforindex($frame, $transparentIndex);
            $transparentIndexNew = imagecolorallocate(
                $newImage,
                $transparentColor['red'],
                $transparentColor['green'],
                $transparentColor['blue']
            );
            imagefill($newImage, 0, 0, $transparentIndexNew);
            imagecolortransparent($newImage, $transparentIndexNew);
        } else {
            $transparent = imagecolorallocatealpha($newImage, 0, 0, 0, 127);
            imagefill($newImage, 0, 0, $transparent);
            imagesavealpha($newImage, true);
            $this->hasAlphaPixels = true;
        }

        imagecopy(
            $newImage,
            $frame,
            0,
            0,
            $srcX,
            $srcY,
            $newWidth,
            $newHeight
        );

        if ($this->getExtension() === 'gif') {
            imagetruecolortopalette($newImage, true, 256);
        }

        $frame = $newImage;

        return [$newWidth, $newHeight];
    }

    /**
     * {@inheritdoc}
     */
    public function rotate(
        float $angle,
        string $backgroundColor = 'transparent'
    ): void {
        $this->applyToAllFrames(function (&$frame) use (
            $angle,
            $backgroundColor
        ) {
            $angle = fmod($angle, 360);
            if ($angle < 0) $angle += 360;
            if ($angle == 0) return;

            $srcWidth = imagesx($frame);
            $srcHeight = imagesy($frame);
            $radians = deg2rad($angle);
            $cos = cos($radians);
            $sin = sin($radians);
            $newWidth = abs($srcWidth * $cos) + abs($srcHeight * $sin);
            $newHeight = abs($srcWidth * $sin) + abs($srcHeight * $cos);
            $rotated = imagecreatetruecolor((int)round($newWidth), (int)round($newHeight));

            if (strtolower($backgroundColor) === 'transparent') {
                $this->hasAlphaPixels = true;
                imagesavealpha($rotated, true);
                $background = imagecolorallocatealpha($rotated, 0, 0, 0, 127);
                imagefill($rotated, 0, 0, $background);
            } else {
                $rgb = $this->hexToRgb($backgroundColor);
                $background = imagecolorallocate($rotated, $rgb[0], $rgb[1], $rgb[2]);
                imagefill($rotated, 0, 0, $background);
            }

            $transparentColor = imagecolortransparent($frame);
            if ($transparentColor == -1) {
                $transparentColor = $background;
            }

            $rotatedImage = imagerotate($frame, $angle, $transparentColor);
            $rotatedWidth = imagesx($rotatedImage);
            $rotatedHeight = imagesy($rotatedImage);
            $offsetX = (int)(($newWidth - $rotatedWidth) / 2);
            $offsetY = (int)(($newHeight - $rotatedHeight) / 2);

            imagecopy(
                $rotated,
                $rotatedImage,
                $offsetX,
                $offsetY,
                0,
                0,
                $rotatedWidth,
                $rotatedHeight
            );

            if (strtolower($backgroundColor) === 'transparent') {
                $this->hasAlphaPixels = true;
                imagesavealpha($rotated, true);
            }

            $frame = $rotated;
        });
    }

    /**
     * {@inheritdoc}
     */
    public function flip(string $mode = 'horizontal'): void
    {
        $this->applyToAllFrames(function (&$frame) use ($mode) {
            $this->applyFlipToFrame($frame, $mode);
        });
    }

    /**
     * Apply flip to frame
     * 
     * @param GdImage $frame GD image resource
     * @param string $mode Flip mode
     */
    private function applyFlipToFrame(&$frame, string $mode): void
    {
        $frameWidth = imagesx($frame);
        $frameHeight = imagesy($frame);

        $newImage = imagecreatetruecolor($frameWidth, $frameHeight);
        $this->preserveTransparency($newImage);

        switch ($mode) {
            case 'horizontal':
                for ($x = 0; $x < $frameWidth; $x++) {
                    imagecopy(
                        $newImage,
                        $frame,
                        $x,
                        0,
                        $frameWidth - $x - 1,
                        0,
                        1,
                        $frameHeight
                    );
                }
                break;
            case 'vertical':
                for ($y = 0; $y < $frameHeight; $y++) {
                    imagecopy(
                        $newImage,
                        $frame,
                        0,
                        $y,
                        0,
                        $frameHeight - $y - 1,
                        $frameWidth,
                        1
                    );
                }
                break;
            default:
                throw new \InvalidArgumentException("Invalid flip mode: {$mode}");
        }

        $frame = $newImage;
    }

    /**
     * {@inheritdoc}
     */
    public function blur(int $amount = 1): void
    {
        $amount = max(0, $amount);

        $matrix = [
            [1, 2, 1],
            [2, 4, 2],
            [1, 2, 1]
        ];

        $this->applyToAllFrames(function (&$frame) use ($amount, $matrix) {
            for ($i = 0; $i < $amount; $i++) {
                imageconvolution($frame, $matrix, 16, 0.5);
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function sharpen(int $amount = 1): void
    {
        $amount = max(0, $amount);

        $this->applyToAllFrames(function (&$frame) use ($amount) {
            $strength = $amount / 10;

            $matrix = [
                [-$strength, -$strength, -$strength],
                [-$strength, 8 * $strength + 1, -$strength],
                [-$strength, -$strength, -$strength]
            ];

            $sum = 0;
            foreach ($matrix as $row) {
                foreach ($row as $value) {
                    $sum += $value;
                }
            }

            if (abs($sum) < 0.001) $sum = 1;

            imageconvolution($frame, $matrix, $sum, 0);
        });
    }

    /**
     * {@inheritdoc}
     */
    public function brightness(int $level): void
    {
        $level = max(-100, min(100, $level));
        $offset = (int) round($level * 2.55);

        $this->applyToAllFrames(function (&$frame) use ($offset) {
            imagefilter($frame, IMG_FILTER_BRIGHTNESS, $offset);
        });
    }

    /**
     * {@inheritdoc}
     */
    public function contrast(int $level): void
    {
        $level = max(-100, min(100, $level));

        $this->applyToAllFrames(function (&$frame) use ($level) {
            imagefilter($frame, IMG_FILTER_CONTRAST, -$level);
        });
    }

    /**
     * {@inheritdoc}
     */
    public function gamma(float $correction): void
    {
        $this->applyToAllFrames(function (&$frame) use ($correction) {
            imagegammacorrect($frame, 1.0, $correction);
        });
    }

    /**
     * {@inheritdoc}
     */
    public function invert(): void
    {
        $this->applyToAllFrames(function (&$frame) {
            imagefilter(
                $frame,
                IMG_FILTER_NEGATE
            );
        });
    }

    /**
     * {@inheritdoc}
     */
    public function colorize(int $red, int $green, int $blue): void
    {
        $this->applyToAllFrames(function (&$frame) use ($red, $green, $blue) {
            imagefilter($frame, IMG_FILTER_COLORIZE, $red, $green, $blue);
        });
    }

    /**
     * {@inheritdoc}
     */
    public function greyscale(): void
    {
        $this->applyToAllFrames(function (&$frame) {
            imagefilter($frame, IMG_FILTER_GRAYSCALE);
        });
    }

    /**
     * {@inheritdoc}
     */
    public function sepia(): void
    {
        $this->applyToAllFrames(function (&$frame) {
            $width = imagesx($frame);
            $height = imagesy($frame);

            $temp = imagecreatetruecolor($width, $height);
            imagealphablending($temp, false);
            imagesavealpha($temp, true);
            imagecopy($temp, $frame, 0, 0, 0, 0, $width, $height);

            for ($x = 0; $x < $width; $x++) {
                for ($y = 0; $y < $height; $y++) {
                    $color = imagecolorat($temp, $x, $y);

                    $a = ($color >> 24) & 0xFF;
                    $r = ($color >> 16) & 0xFF;
                    $g = ($color >> 8) & 0xFF;
                    $b = $color & 0xFF;

                    $sepiaR = min(255, (int) round(0.393 * $r + 0.769 * $g + 0.189 * $b));
                    $sepiaG = min(255, (int) round(0.349 * $r + 0.686 * $g + 0.168 * $b));
                    $sepiaB = min(255, (int) round(0.272 * $r + 0.534 * $g + 0.131 * $b));

                    $newColor = imagecolorallocatealpha(
                        $temp,
                        $sepiaR,
                        $sepiaG,
                        $sepiaB,
                        $a
                    );

                    imagesetpixel($temp, $x, $y, $newColor);
                    imagecolordeallocate($temp, $newColor);
                }
            }

            imagecopy($frame, $temp, 0, 0, 0, 0, $width, $height);
        });
    }
    /**
     * {@inheritdoc}
     */
    public function pixelate(int $size): void
    {
        $size = max(1, $size);

        $this->applyToAllFrames(function (&$frame) use ($size) {
            imagefilter($frame, IMG_FILTER_PIXELATE, $size, true);
        });
    }

    /**
     * {@inheritdoc}
     */
    public function watermark(
        mixed $watermark,
        string $position = 'bottom-right',
        int $offsetX = 10,
        int $offsetY = 10
    ): void {
        if (is_string($watermark)) {
            $watermarkData = @file_get_contents($watermark);

            if ($watermarkData === false) {
                throw ImageException::fileNotFound($watermark);
            }

            $watermarkImage = @imagecreatefromstring($watermarkData);

            if (!$watermarkImage instanceof GdImage) {
                throw ImageException::invalidImage($watermark);
            }
        } elseif ($watermark instanceof GdImage) {
            $watermarkImage = $watermark;
        } else {
            throw ImageException::invalidInput();
        }

        $watermarkWidth = imagesx($watermarkImage);
        $watermarkHeight = imagesy($watermarkImage);

        $this->applyToAllFrames(function (&$frame) use (
            $watermarkImage,
            $position,
            $offsetX,
            $offsetY,
            $watermarkWidth,
            $watermarkHeight
        ) {
            $this->applyWatermarkToFrame(
                $frame,
                $watermarkImage,
                $position,
                $offsetX,
                $offsetY,
                $watermarkWidth,
                $watermarkHeight
            );
        });
    }

    /**
     * Apply watermark to frame
     *
     * @param GdImage $frame Target frame
     * @param GdImage $watermarkImage Watermark image
     * @param string $position Position
     * @param int $offsetX Horizontal offset
     * @param int $offsetY Vertical offset
     * @param int $watermarkWidth Watermark width
     * @param int $watermarkHeight Watermark height
     */
    private function applyWatermarkToFrame(
        GdImage &$frame,
        GdImage $watermarkImage,
        string $position,
        int $offsetX,
        int $offsetY,
        int $watermarkWidth,
        int $watermarkHeight
    ): void {
        $frameWidth = imagesx($frame);
        $frameHeight = imagesy($frame);

        list($x, $y) = $this->calculatePosition(
            $position,
            $frameWidth,
            $frameHeight,
            $watermarkWidth,
            $watermarkHeight,
            $offsetX,
            $offsetY
        );

        imagealphablending($frame, true);
        imagecopy(
            $frame,
            $watermarkImage,
            $x,
            $y,
            0,
            0,
            $watermarkWidth,
            $watermarkHeight
        );
    }

    /**
     * {@inheritdoc}
     */
    public function stripExif(): void
    {
        if (!$this->image instanceof GdImage) {
            return;
        }

        if (in_array($this->getExtension(), ['gif', 'webp'], true)) {
            if (
                $this->isAnimated() &&
                !$this->gifComposited &&
                !empty($this->gif['frames'])
            ) {
                $this->compositeGifFrames();
            }

            $this->gifModified = true;
        }
    }

    /**
     * Preserve transparency for PNG and GIF
     *
     * @param GdImage|null $image GD image resource
     * @param bool $fillTransparent Whether to fill with transparent color
     */
    private function preserveTransparency(
        $image = null,
        bool $fillTransparent = false
    ): void {
        $target = $image ?: $this->image;

        if (
            in_array(
                $this->getExtension(),
                ['png', 'gif', 'webp']
            )
        ) {
            if ($fillTransparent && $image !== null) {
                $this->hasAlphaPixels = true;
            }

            imagealphablending($target, false);

            if ($this->hasAlphaPixels) {
                imagesavealpha($target, true);
            }

            if ($fillTransparent && $image !== null) {
                $transparent = imagecolorallocatealpha(
                    $target,
                    255,
                    255,
                    255,
                    127
                );
                imagefill($target, 0, 0, $transparent);
            }
        } else {
            imagealphablending($target, true);
        }
    }

    /**
     * Detect whether a PNG source actually contains transparency
     */
    private function detectPngAlphaFromPath(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return true;
        }

        $bytes = (string) fread($handle, 65536);
        fclose($handle);

        return $this->detectPngAlpha($bytes);
    }

    /**
     * Detect transparency from PNG header bytes (IHDR color type + tRNS chunk)
     */
    private function detectPngAlpha(string $bytes): bool
    {
        if (strlen($bytes) < 33 || substr($bytes, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return true;
        }

        if (in_array(ord($bytes[25]), [4, 6], true)) {
            return true;
        }

        $offset = 33;
        $length = strlen($bytes);

        while ($offset + 8 <= $length) {
            $chunkLength = (int) unpack('N', substr($bytes, $offset, 4))[1];
            $chunkType = substr($bytes, $offset + 4, 4);

            if ($chunkType === 'tRNS') {
                return true;
            }

            if ($chunkType === 'IDAT') {
                return false;
            }

            $offset += 12 + $chunkLength;
        }

        return true;
    }

    /**
     * Reduce an opaque truecolor image to a palette for an explicit
     * quality below 95 (PNG pixels stay untouched at 95+)
     */
    private function applyPngQuality(int $quality): void
    {
        if (
            $quality >= 95 ||
            !$this->image instanceof \GdImage ||
            $this->hasAlphaPixels ||
            !imageistruecolor($this->image)
        ) {
            return;
        }

        imagetruecolortopalette(
            $this->image,
            true,
            $this->calculateRealColors($quality, 256)
        );
    }
}
