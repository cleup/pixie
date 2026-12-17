<?php

namespace Cleup\Pixie\Drivers\Imagick;

use Imagick;
use ImagickPixel;
use Cleup\Pixie\Driver;
use Cleup\Pixie\Exceptions\DriverException;
use Cleup\Pixie\Exceptions\ImageException;
use Cleup\Pixie\Optimizers\NativeGifOptimizer;

class ImagickDriver extends Driver
{
    /**
     * @var \Imagick
     */
    private $image;

    /**
     * @var string|null Original GIF bytes for lossless passthrough
     */
    private ?string $gifSource = null;

    /**
     * @var string|null Original animated WEBP bytes while untouched
     */
    private ?string $webpSource = null;

    /**
     * @var bool Whether frames were modified by an image operation
     */
    private bool $gifModified = false;

    /**
     * Constructor
     * 
     * @throws DriverException When Imagick extension is not loaded
     */
    public function __construct()
    {
        parent::__construct();

        if (!extension_loaded('imagick')) {
            throw DriverException::notAvailable('Imagick');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function loadFromPath(string $path): void
    {
        if (!file_exists($path)) {
            throw ImageException::fileNotFound($path);
        }

        $mimeType = $this->getMimeTypeFromFile($path);
        $extension = $this->getExtensionFromMimeType($mimeType);

        $this->resetState();
        $this->setPath($path);
        $this->setMimeType($mimeType);
        $this->setExtension($extension);

        try {
            $this->image = new Imagick();
            $this->image->setBackgroundColor(
                new ImagickPixel('white')
            );

            $this->image->readImage($path);
            $this->fixBlackImageIssue();

            $this->setIsAnimated(
                $this->image->getNumberImages() > 1
            );

            $this->applyCanvasSize();

            $sourceBytes = (string) file_get_contents($path);
            $this->storeGifSource($sourceBytes);
            $this->storeWebpSource($sourceBytes);

            $this->image->setImageBackgroundColor(
                new ImagickPixel('transparent')
            );

            if (in_array($this->getExtension(), ['jpeg', 'jpg'])) {
                $this->image->setImageColorspace(Imagick::COLORSPACE_SRGB);
            }
        } catch (\Exception $e) {
            throw ImageException::invalidImage($path);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function loadFromString(string $data): void
    {
        $mimeType = $this->getMimeTypeFromString($data);
        $extension = $this->getExtensionFromMimeType($mimeType);

        $this->resetState();
        $this->setMimeType($mimeType);
        $this->setExtension($extension);

        try {
            $this->image = new Imagick();
            $this->image->setBackgroundColor(
                new ImagickPixel('white')
            );

            $this->image->readImageBlob($data);
            $this->fixBlackImageIssue();

            $this->setIsAnimated(
                $this->image->getNumberImages() > 1
            );

            $this->applyCanvasSize();
            $this->storeGifSource($data);
            $this->storeWebpSource($data);

            $this->image->setImageBackgroundColor(
                new ImagickPixel('transparent')
            );

            if (in_array($this->getExtension(), ['jpeg', 'jpg'])) {
                $this->image->setImageColorspace(Imagick::COLORSPACE_SRGB);
            }
        } catch (\Exception $e) {
            throw ImageException::invalidImage('string data');
        }
    }

    /**
     * Reset per-load state so an instance can be reused for another image
     */
    private function resetState(): void
    {
        $this->image = null;
        $this->gifSource = null;
        $this->webpSource = null;
        $this->gifModified = false;
        $this->setPath('');
        $this->setIsAnimated(false);
        $this->setWidth(0);
        $this->setHeight(0);
        $this->setMimeType('');
        $this->setExtension('');
    }

    /**
     * {@inheritdoc}
     */
    public function save(
        string $path,
        ?int $quality = null,
        ?string $format = null
    ): bool {
        if (!$this->image instanceof Imagick) {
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

        if (
            !is_dir($dir) &&
            !@mkdir($dir, 0755, true) &&
            !is_dir($dir)
        ) {
            throw ImageException::directoryNotFound($dir);
        }

        if ($format === 'webp' && $this->isAnimated()) {
            if (
                $quality === null &&
                !$this->gifModified &&
                $this->webpSource !== null
            ) {
                return file_put_contents($path, $this->webpSource) !== false;
            }

            try {
                return $this->saveAnimatedWebp(
                    $path,
                    $this->normalizeQuality($quality, 'webp')
                );
            } catch (ImageException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw ImageException::operationFailed('save', $e);
            }
        }

        if ($format === 'gif') {
            $quality = $this->normalizeQuality($quality, 'gif');
        }

        if (
            $format === 'gif' &&
            $this->isEnabledGifsicle() &&
            $this->getGifsicle() !== null
        ) {
            return $this->saveGifOptimally($path, $quality);
        }

        $quality = $this->normalizeQuality($quality, $format);

        try {
            if ($format === 'gif') {
                return $this->saveGifWithColorReduction($path, $quality);
            }

            $image = $this->prepareImageForSave($format, $quality);

            return $image->writeImage($path);
        } catch (ImageException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw ImageException::operationFailed('save', $e);
        }
    }

    /**
     * Save animated WEBP preserving all frames
     *
     * @param string $path Output file path
     * @param int $quality Quality level (0-100)
     * @return bool Success status
     * @throws \Exception When the ImageMagick build cannot write animated WEBP
     */
    private function saveAnimatedWebp(
        string $path,
        int $quality
    ): bool {
        $image = clone $this->image;
        $image = $image->coalesceImages();
        $image->stripImage();
        $image->setImageFormat('WEBP');
        $image->setImageCompressionQuality($quality);
        $image->setOption('webp:method', (string) $this->getWebpMethod($quality));
        $image->setOption('webp:auto-filter', 'true');

        foreach ($image as $frame) {
            $frame->setImageFormat('WEBP');
            $frame->setImageCompressionQuality($quality);
            $frame->setOption('webp:method', (string) $this->getWebpMethod($quality));
            $frame->setOption('webp:auto-filter', 'true');
        }

        $dir = dirname($path);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw ImageException::directoryNotFound($dir);
        }

        return $image->writeImages($path, true);
    }

    /**
     * Direct GIF save without gifsicle
     * 
     * @param string $path Output file path
     * @param int|null $quality Quality level
     * @return bool
     */
    protected function saveGifDirect(
        string $path,
        ?int $quality = null
    ): bool {
        return $this->saveGifWithColorReduction(
            $path,
            $this->normalizeQuality($quality, 'gif')
        );
    }

    /**
     * Save GIF with palette reduction and frame optimization
     *
     * @param string $path Output file path
     * @param int $quality Quality level (0-100)
     * @return bool Success status
     */
    private function saveGifWithColorReduction(
        string $path,
        int $quality
    ): bool {
        try {
            if ($this->isAnimated()) {
                $data = $this->encodeAnimatedGifNative($quality);

                if ($data === '') {
                    return false;
                }

                $data = $this->gifNeverLarger($data);

                $dir = dirname($path);

                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }

                return file_put_contents($path, $data) !== false;
            }

            return $this->saveStaticGif($path, $quality);
        } catch (\Exception $e) {
            return $this->saveGifSimple($path);
        }
    }

    /**
     * Encode an animated GIF through the native optimizer.
     *
     * @param int $quality Quality level (0-100)
     * @return string GIF binary data
     */
    private function encodeAnimatedGifNative(int $quality): string
    {
        $image = clone $this->image;
        $image = $image->coalesceImages();

        $frames = [];
        $delays = [];
        $image->setFirstIterator();

        do {
            $image->setImageFormat('PNG');
            $frameImage = @imagecreatefromstring(
                $image->getImageBlob()
            );

            if ($frameImage instanceof \GdImage) {
                $frames[] = $frameImage;
                $delays[] = $image->getImageDelay();
            }
        } while ($image->nextImage());

        if (empty($frames)) {
            return '';
        }

        $image->setFirstIterator();
        $iterations = $image->getImageIterations();
        $pageGeometry = $image->getImagePage();
        $image->destroy();

        $sourceSize = (!$this->gifModified && $this->gifSource !== null)
            ? strlen($this->gifSource)
            : null;

        return (new NativeGifOptimizer())->encodeFramesAdaptive(
            $frames,
            $delays,
            $iterations === 1 ? null : $iterations,
            (int) $pageGeometry['width'],
            (int) $pageGeometry['height'],
            $this->calculateRealColors($quality, 256),
            $quality,
            $sourceSize
        );
    }

    /**
     * Save a static GIF with quality-based color reduction
     *
     * @param string $path Output file path
     * @param int $quality Quality level (0-100)
     * @return bool Success status
     */
    private function saveStaticGif(
        string $path,
        int $quality
    ): bool {
        $data = $this->prepareStaticGif($quality)->getImagesBlob();

        return file_put_contents($path, $this->gifNeverLarger($data)) !== false;
    }

    /**
     * Prepare a GIF image with quality-based color reduction
     *
     * @param int $quality Quality level (0-100)
     * @return Imagick Prepared GIF image
     */
    private function prepareStaticGif(int $quality): Imagick
    {
        $image = clone $this->image;
        $this->removeAllMetadataReal($image);
        $image->setImageFormat('GIF');

        $currentColors = $image->getImageColors();
        $colors = $this->calculateGifBudget($quality, $currentColors);

        if ($currentColors < 1 || $colors < $currentColors) {
            $image->quantizeImage(
                $colors,
                Imagick::COLORSPACE_SRGB,
                0,
                false,
                false
            );
        }

        return $image;
    }

    /**
     * Remove all metadata from image
     * 
     * @param Imagick $image Image object
     */
    private function removeAllMetadataReal(Imagick $image): void
    {
        try {
            $image->stripImage();

            $profiles = $image->getImageProfiles('*', false);
            foreach (array_keys($profiles) as $profileName) {
                try {
                    $image->removeImageProfile($profileName);
                } catch (\Exception $e) {
                }
            }

            $image->setImageProperty('comment', '');
            $image->setImageProperty('date:create', '');
            $image->setImageProperty('date:modify', '');
            $image->setImageProperty('software', '');
        } catch (\Exception $e) {
            $image->stripImage();
        }
    }

    /**
     * Simple GIF save without optimization
     * 
     * @param string $path Output file path
     * @return bool Success status
     */
    private function saveGifSimple(string $path): bool
    {
        $image = clone $this->image;

        if ($this->isAnimated()) {
            return $image->writeImages($path, true);
        }

        return $image->writeImage($path);
    }

    /**
     * {@inheritdoc}
     */
    public function getString(
        ?string $format = null,
        ?int $quality = null
    ): string {
        if (!$this->image instanceof Imagick) {
            throw $this->getPath() === ''
                ? ImageException::invalidInput()
                : ImageException::invalidImage($this->getPath());
        }

        $format = strtolower($format ?: $this->getExtension());

        if ($format === 'webp' && $this->isAnimated()) {
            if (
                $quality === null &&
                !$this->gifModified &&
                $this->webpSource !== null
            ) {
                return $this->webpSource;
            }

            $tempFile = $this->createTempFilePath();
            $webpQuality = $this->normalizeQuality($quality, 'webp');

            try {
                if (!$this->saveAnimatedWebp($tempFile, $webpQuality)) {
                    throw ImageException::operationFailed('get string');
                }

                return $this->getTempFile($tempFile);
            } catch (ImageException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw ImageException::operationFailed('get string', $e);
            } finally {
                if (is_file($tempFile)) {
                    @unlink($tempFile);
                }
            }
        }

        if ($format === 'gif') {
            $quality = $this->normalizeQuality($quality, 'gif');
        }

        if (
            $format === 'gif' &&
            $this->isEnabledGifsicle() &&
            $this->getGifsicle() !== null
        ) {
            $tempFile = $this->createTempFilePath();

            try {
                if ($this->saveGifOptimally($tempFile, $quality)) {
                    return $this->getTempFile($tempFile);
                }
            } finally {
                if (is_file($tempFile)) {
                    @unlink($tempFile);
                }
            }
        }

        $quality = $this->normalizeQuality($quality, $format);

        try {
            if ($format === 'gif') {
                if ($this->isAnimated()) {
                    return $this->gifNeverLarger(
                        $this->encodeAnimatedGifNative($quality)
                    );
                }

                return $this->gifNeverLarger(
                    $this->prepareStaticGif($quality)->getImagesBlob()
                );
            }

            $image = $this->prepareImageForSave($format, $quality);

            return $image->getImagesBlob();
        } catch (ImageException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw ImageException::operationFailed('get string', $e);
        }
    }

    /**
     * Store the canvas geometry after loading.
     */
    private function applyCanvasSize(): void
    {
        if ($this->isAnimated()) {
            $this->image->setFirstIterator();
            $pageGeometry = $this->image->getImagePage();
            $this->setWidth((int) $pageGeometry['width']);
            $this->setHeight((int) $pageGeometry['height']);

            return;
        }

        $this->setWidth($this->image->getImageWidth());
        $this->setHeight($this->image->getImageHeight());
    }

    /**
     * Remember original GIF bytes while frames are untouched
     *
     * @param string $sourceBytes Original file bytes
     */
    private function storeGifSource(string $sourceBytes): void
    {
        if ($this->getExtension() === 'gif') {
            $this->gifSource = $sourceBytes;
            $this->gifModified = false;

            return;
        }

        $this->gifSource = null;
    }

    /**
     * Remember original animated WEBP bytes while frames are untouched
     *
     * @param string $sourceBytes Original file bytes
     */
    private function storeWebpSource(string $sourceBytes): void
    {
        if ($this->isAnimated() && $this->getExtension() === 'webp') {
            $this->webpSource = $sourceBytes;

            return;
        }

        $this->webpSource = null;
    }

    /**
     * Original GIF bytes when nothing was modified and no lossy
     * quality was requested
     *
     * @param int|null $quality Quality level
     * @return string|null
     */
    /**
     * Ensure an image has been loaded
     *
     * @throws ImageException When no image is loaded
     */
    private function ensureImage(): void
    {
        if ($this->image instanceof Imagick) {
            return;
        }

        throw $this->getPath() === ''
            ? ImageException::invalidInput()
            : ImageException::invalidImage($this->getPath());
    }

    /**
     * Run an operation on coalesced animated frames and deconstruct afterwards
     *
     * @param callable $operation Operation to run
     * @throws ImageException When no image is loaded
     */
    private function withCoalesced(callable $operation): void
    {
        $this->ensureImage();

        $wasCoalesced = false;

        if ($this->isAnimated()) {
            $this->image = $this->image->coalesceImages();
            $wasCoalesced = true;
        }

        if ($this->isAnimated() || $this->getExtension() === 'gif') {
            $this->gifModified = true;
        }

        $operation();

        if ($wasCoalesced) {
            $this->image = $this->image->deconstructImages();
        }
    }

    /**
     * A re-encoded untouched GIF must never be larger than its source
     */
    private function gifNeverLarger(string $data): string
    {
        if (
            !$this->gifModified &&
            $this->gifSource !== null &&
            strlen($data) >= strlen($this->gifSource)
        ) {
            return $this->gifSource;
        }

        return $data;
    }

    /**
     * {@inheritdoc}
     */
    public function getResource()
    {
        return $this->image;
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
        $this->ensureImage();
        $this->image = $this->image->coalesceImages();

        if ($this->isAnimated() || $this->getExtension() === 'gif') {
            $this->gifModified = true;
        }

        try {
            if (!$upscale && !$this->isUpscale()) {
                $originalWidth = $this->image->getImageWidth();
                $originalHeight = $this->image->getImageHeight();

                if ($width > $originalWidth || $height > $originalHeight) {
                    $width = min($width, $originalWidth);
                    $height = min($height, $originalHeight);
                }
            }

            do {
                $this->image->resizeImage(
                    $width,
                    $height,
                    Imagick::FILTER_LANCZOS,
                    1,
                    $preserveAspectRatio
                );

                $currentWidth = $this->image->getImageWidth();
                $currentHeight = $this->image->getImageHeight();

                $this->image->setImagePage($currentWidth, $currentHeight, 0, 0);
            } while ($this->image->nextImage());

            $this->image = $this->image->deconstructImages();

            $this->setWidth(
                $this->image->getImageWidth()
            );

            $this->setHeight(
                $this->image->getImageHeight()
            );
        } catch (\Exception $e) {
            throw ImageException::operationFailed('resize');
        }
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
        $this->ensureImage();
        $currentWidth = $this->getWidth();
        $currentHeight = $this->getHeight();

        if ($currentWidth < 1 || $currentHeight < 1) {
            throw ImageException::invalidImage($this->getPath());
        }

        $scale = max($width / $currentWidth, $height / $currentHeight);

        if (!$upscale && !$this->isUpscale() && $scale > 1.0) {
            $scale = 1.0;
        }

        $newWidth = max(1, (int) round($currentWidth * $scale));
        $newHeight = max(1, (int) round($currentHeight * $scale));

        $this->resize($newWidth, $newHeight, true, true);

        $x = max(0, (int) (($newWidth - $width) / 2));
        $y = max(0, (int) (($newHeight - $height) / 2));
        $cropWidth = min($width, $newWidth);
        $cropHeight = min($height, $newHeight);

        $this->crop($x, $y, $cropWidth, $cropHeight);
    }

    /**
     * {@inheritdoc}
     */
    public function resizeCanvas(
        int $width,
        int $height,
        string $position = 'center'
    ): void {
        $this->withCoalesced(function () use ($width, $height, $position) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $this->resizeFrameCanvas($frame, $width, $height, $position);
                        $frame->setImagePage($width, $height, 0, 0);
                    }
                } else {
                    $this->resizeFrameCanvas(
                        $this->image,
                        $width,
                        $height,
                        $position
                    );
                    $this->image->setImagePage($width, $height, 0, 0);
                }

                $this->setWidth($width);
                $this->setHeight($height);
            } catch (\Exception $e) {
                throw ImageException::operationFailed('resize canvas');
            }
        });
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
        $this->withCoalesced(function () use (
            $x,
            $y,
            $width,
            $height
        ) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->cropImage($width, $height, $x, $y);
                        $frame->setImagePage(0, 0, 0, 0);
                    }
                } else {
                    $this->image->cropImage($width, $height, $x, $y);
                    $this->image->setImagePage(0, 0, 0, 0);
                }

                $this->setWidth($width);
                $this->setHeight($height);
            } catch (\Exception $e) {
                throw ImageException::operationFailed('crop');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function rotate(
        float $angle,
        string $backgroundColor = 'transparent'
    ): void {

        $this->withCoalesced(function () use ($angle, $backgroundColor) {
            try {
                $correctedAngle = -$angle;

                if (strtolower($backgroundColor) === 'transparent') {
                    $background = 'none';
                    $pixel = new ImagickPixel($background);
                } else {
                    $pixel = new ImagickPixel($backgroundColor);
                }

                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->rotateImage($pixel, $correctedAngle);
                        $frame->setImagePage(
                            $frame->getImageWidth(),
                            $frame->getImageHeight(),
                            0,
                            0
                        );
                    }
                } else {
                    $this->image->rotateImage($pixel, $correctedAngle);
                }

                $this->setWidth(
                    $this->image->getImageWidth()
                );

                $this->setHeight(
                    $this->image->getImageHeight()
                );
            } catch (\Exception $e) {
                throw ImageException::operationFailed('rotate', $e);
            }
        });
    }
    /**
     * {@inheritdoc}
     */
    public function flip(string $mode = 'horizontal'): void
    {
        if (!in_array($mode, ['horizontal', 'vertical'], true)) {
            throw new \InvalidArgumentException("Invalid flip mode: {$mode}");
        }

        $this->withCoalesced(function () use ($mode) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        if ($mode === 'horizontal') {
                            $frame->flopImage();
                        } else {
                            $frame->flipImage();
                        }
                    }
                } else {
                    if ($mode === 'horizontal') {
                        $this->image->flopImage();
                    } else {
                        $this->image->flipImage();
                    }
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('flip');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function blur(int $amount = 1): void
    {
        $amount = max(0, $amount);

        if ($amount === 0) {
            return;
        }

        $this->ensureImage();

        if ($this->isAnimated() || $this->getExtension() === 'gif') {
            $this->gifModified = true;
        }

        if ($this->isAnimated()) {
            $this->applyBlurToAnimatedGif($amount);
        } else {
            $this->applyBlurToStaticImage($amount);
        }
    }

    /**
     * Apply blur to static image
     * 
     * @param int $amount
     */
    private function applyBlurToStaticImage(int $amount): void
    {
        try {
            $this->image->blurImage(0, 0.7 * sqrt($amount));
        } catch (\Exception $e) {
            throw ImageException::operationFailed('blur');
        }
    }

    /**
     * Apply blur to animated GIF
     * 
     * @param int $amount
     */
    private function applyBlurToAnimatedGif(int $amount): void
    {
        try {
            $image = clone $this->image;
            $image = $image->coalesceImages();
            $this->gifModified = true;

            $sigma = 0.7 * sqrt($amount);

            foreach ($image as $frame) {
                $frame->blurImage(0, $sigma);

                $frame->setImagePage(
                    $frame->getImageWidth(),
                    $frame->getImageHeight(),
                    0,
                    0
                );
            }

            $image = $image->deconstructImages();

            $this->image->destroy();
            $this->image = $image;

            $this->setWidth(
                $this->image->getImageWidth()
            );

            $this->setHeight(
                $this->image->getImageHeight()
            );
        } catch (\Exception $e) {
            throw ImageException::operationFailed('blur');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function sharpen(int $amount = 1): void
    {
        $amount = max(0, $amount);
        $strength = $amount / 10;
        $kernel = [
            -$strength, -$strength, -$strength,
            -$strength, 8 * $strength + 1, -$strength,
            -$strength, -$strength, -$strength,
        ];
        $channels = Imagick::CHANNEL_RED | Imagick::CHANNEL_GREEN | Imagick::CHANNEL_BLUE;

        $this->withCoalesced(function () use ($kernel, $channels) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->convolveImage($kernel, $channels);
                    }
                } else {
                    $this->image->convolveImage($kernel, $channels);
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('sharpen');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function brightness(int $level): void
    {
        $level = max(-100, min(100, $level));

        $this->withCoalesced(function () use ($level) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->brightnessContrastImage($level, 0);
                    }
                } else {
                    $this->image->brightnessContrastImage($level, 0);
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('brightness');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function contrast(int $level): void
    {
        $level = max(-100, min(100, $level));

        $slope = ((100 + $level) / 100) ** 2;
        $contrast = $level >= 0
            ? 100 * (1 - 1 / $slope)
            : 100 * ($slope - 1);

        $this->withCoalesced(function () use ($contrast) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->brightnessContrastImage(0, $contrast);
                    }
                } else {
                    $this->image->brightnessContrastImage(0, $contrast);
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('contrast');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function gamma(float $correction): void
    {
        $this->withCoalesced(function () use ($correction) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->gammaImage($correction);
                    }
                } else {
                    $this->image->gammaImage($correction);
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('gamma');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function invert(): void
    {
        $this->withCoalesced(function () {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->negateImage(false);
                    }
                } else {
                    $this->image->negateImage(false);
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('invert');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function colorize(int $red, int $green, int $blue): void
    {
        $this->withCoalesced(function () use ($red, $green, $blue) {
            try {
                $quantumRange = $this->image->getQuantumRange();
                $maxQuantum = $quantumRange['quantumRangeLong'];
                $rValue = ($red / 255.0) * $maxQuantum;
                $gValue = ($green / 255.0) * $maxQuantum;
                $bValue = ($blue / 255.0) * $maxQuantum;

                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->evaluateImage(
                            \Imagick::EVALUATE_ADD,
                            $rValue,
                            \Imagick::CHANNEL_RED
                        );
                        $frame->evaluateImage(
                            \Imagick::EVALUATE_ADD,
                            $gValue,
                            \Imagick::CHANNEL_GREEN
                        );
                        $frame->evaluateImage(
                            \Imagick::EVALUATE_ADD,
                            $bValue,
                            \Imagick::CHANNEL_BLUE
                        );
                    }
                } else {
                    $this->image->evaluateImage(
                        \Imagick::EVALUATE_ADD,
                        $rValue,
                        \Imagick::CHANNEL_RED
                    );
                    $this->image->evaluateImage(
                        \Imagick::EVALUATE_ADD,
                        $gValue,
                        \Imagick::CHANNEL_GREEN
                    );
                    $this->image->evaluateImage(
                        \Imagick::EVALUATE_ADD,
                        $bValue,
                        \Imagick::CHANNEL_BLUE
                    );
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('colorize', $e);
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function greyscale(): void
    {
        $matrix = [
            0.299, 0.587, 0.114, 0, 0,
            0.299, 0.587, 0.114, 0, 0,
            0.299, 0.587, 0.114, 0, 0,
            0, 0, 0, 1, 0,
            0, 0, 0, 0, 1,
        ];

        $this->withCoalesced(function () use ($matrix) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->colorMatrixImage($matrix);
                        $frame->setImageType(
                            $frame->getImageAlphaChannel()
                                ? Imagick::IMGTYPE_GRAYSCALEMATTE
                                : Imagick::IMGTYPE_GRAYSCALE
                        );
                    }
                } else {
                    $this->image->colorMatrixImage($matrix);
                    $this->image->setImageType(
                        $this->image->getImageAlphaChannel()
                            ? Imagick::IMGTYPE_GRAYSCALEMATTE
                            : Imagick::IMGTYPE_GRAYSCALE
                    );
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('greyscale');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function sepia(): void
    {
        $matrix = [
            0.393, 0.769, 0.189, 0, 0,
            0.349, 0.686, 0.168, 0, 0,
            0.272, 0.534, 0.131, 0, 0,
            0, 0, 0, 1, 0,
            0, 0, 0, 0, 1,
        ];

        $this->withCoalesced(function () use ($matrix) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->colorMatrixImage($matrix);
                    }
                } else {
                    $this->image->colorMatrixImage($matrix);
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('sepia');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function pixelate(int $size): void
    {
        $size = max(1, $size);

        $this->withCoalesced(function () use ($size) {
            try {
                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $this->applyPixelateToFrame($frame, $size);
                    }
                } else {
                    $this->applyPixelateToFrame($this->image, $size);
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('pixelate');
            }
        });
    }

    /**
     * Apply pixelation to a single frame
     *
     * @param Imagick $frame Image frame
     * @param int $size Block size
     */
    private function applyPixelateToFrame(Imagick $frame, int $size): void
    {
        $width = $frame->getImageWidth();
        $height = $frame->getImageHeight();
        $columns = intdiv($width, $size);
        $rows = intdiv($height, $size);
        $fullWidth = $columns * $size;
        $fullHeight = $rows * $size;

        if ($columns === 0 && $rows === 0) {
            $frame->resizeImage(1, 1, Imagick::FILTER_BOX, 1);
            $frame->resizeImage($width, $height, Imagick::FILTER_POINT, 1);

            return;
        }

        $regions = [];

        if ($columns > 0 && $rows > 0) {
            $regions[] = [$fullWidth, $fullHeight, 0, 0, $columns, $rows];
        }

        if ($width > $fullWidth) {
            if ($rows > 0) {
                $regions[] = [
                    $width - $fullWidth,
                    $fullHeight,
                    $fullWidth,
                    0,
                    1,
                    $rows,
                ];
            }

            $cornerY = $rows > 0 ? $fullHeight : 0;
            $cornerHeight = $height - $cornerY;

            if ($cornerHeight > 0) {
                $regions[] = [
                    $width - $fullWidth,
                    $cornerHeight,
                    $fullWidth,
                    $cornerY,
                    1,
                    1,
                ];
            }
        }

        if ($columns > 0 && $height > $fullHeight) {
            $regions[] = [
                $fullWidth,
                $height - $fullHeight,
                0,
                $fullHeight,
                $columns,
                1,
            ];
        }

        foreach ($regions as [$regionWidth, $regionHeight, $offsetX, $offsetY, $blocksX, $blocksY]) {
            $region = $frame->getImageRegion(
                $regionWidth,
                $regionHeight,
                $offsetX,
                $offsetY
            );
            $region->setImagePage(0, 0, 0, 0);
            $region->resizeImage($blocksX, $blocksY, Imagick::FILTER_BOX, 1);
            $region->resizeImage($regionWidth, $regionHeight, Imagick::FILTER_POINT, 1);
            $frame->compositeImage(
                $region,
                Imagick::COMPOSITE_COPY,
                $offsetX,
                $offsetY
            );
            $region->clear();
        }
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
        $this->withCoalesced(function () use (
            $watermark,
            $position,
            $offsetX,
            $offsetY
        ) {
            try {
                if (is_string($watermark)) {
                    $watermarkImage = new Imagick($watermark);
                } else {
                    $watermarkImage = $watermark;
                }

                $watermarkWidth = $watermarkImage->getImageWidth();
                $watermarkHeight = $watermarkImage->getImageHeight();

                list($x, $y) = $this->calculatePosition(
                    $position,
                    $this->getWidth(),
                    $this->getHeight(),
                    $watermarkWidth,
                    $watermarkHeight,
                    $offsetX,
                    $offsetY
                );

                if ($this->isAnimated()) {
                    foreach ($this->image as $frame) {
                        $frame->compositeImage(
                            $watermarkImage,
                            Imagick::COMPOSITE_OVER,
                            $x,
                            $y
                        );
                    }
                } else {
                    $this->image->compositeImage(
                        $watermarkImage,
                        Imagick::COMPOSITE_OVER,
                        $x,
                        $y
                    );
                }
            } catch (\Exception $e) {
                throw ImageException::operationFailed('watermark');
            }
        });
    }

    /**
     * {@inheritdoc}
     */
    public function stripExif(): void
    {
        $this->ensureImage();

        try {
            if ($this->isAnimated()) {
                $this->image->setFirstIterator();

                do {
                    $this->image->stripImage();
                } while ($this->image->nextImage());

                $this->image->setFirstIterator();
            } else {
                $this->image->stripImage();
            }

            if ($this->isAnimated() || $this->getExtension() === 'gif') {
                $this->gifModified = true;
            }
        } catch (\Throwable $e) {
            throw ImageException::operationFailed('strip exif', $e);
        }
    }

    /**
     * Fix black image issue with JPG files
     */
    private function fixBlackImageIssue(): void
    {
        try {
            $format = strtolower($this->image->getImageFormat());

            if (in_array($format, ['jpeg', 'jpg'])) {
                $this->image->setImageColorspace(Imagick::COLORSPACE_SRGB);
                $this->image->setImageType(Imagick::IMGTYPE_TRUECOLOR);
                $this->image->setImageCompression(Imagick::COMPRESSION_JPEG);
                $this->image->setImageCompressionQuality(95);
            }
        } catch (\Exception $e) {
        }
    }

    /**
     * Prepare image for saving with optimal settings
     * 
     * @param string $format Output format
     * @param int $quality Quality level
     * @return Imagick Prepared image
     */
    private function prepareImageForSave(
        string $format,
        int $quality
    ): Imagick {
        $image = clone $this->image;

        switch ($format) {
            case 'webp':
                return $this->processWebp($image, $quality);
            case 'png':
                return $this->processPng($image, $quality);
            case 'jpeg':
            case 'jpg':
                return $this->processJpeg($image, $quality);
            case 'gif':
                return $image;
            case 'bmp':
                return $this->processBmp($image);
            default:
                throw ImageException::unsupportedFormat($format);
        }
    }

    /**
     * Process WEBP with forced quality application
     * 
     * @param Imagick $image Image object
     * @param int $quality Quality level
     * @return Imagick Processed image
     */
    private function processWebp(Imagick $image, int $quality): Imagick
    {
        $webpImage = clone $image;
        $webpImage->setImageFormat('WEBP');
        $webpImage->setImageCompressionQuality($quality);

        if ($quality >= 90) {
            $webpImage->setOption('webp:method', '4');
            $webpImage->setOption('webp:lossless', 'false');
            $webpImage->setOption('webp:alpha-quality', '90');
        } elseif ($quality >= 70) {
            $webpImage->setOption('webp:method', '5');
            $webpImage->setOption('webp:lossless', 'false');
            $webpImage->setOption('webp:alpha-quality', '80');
        } else {
            $webpImage->setOption('webp:method', '6');
            $webpImage->setOption('webp:lossless', 'false');
            $webpImage->setOption('webp:alpha-quality', '60');
        }

        $webpImage->setOption('webp:auto-filter', 'true');
        $webpImage->setOption('webp:preprocessing', '0');

        if ($this->isAnimated()) {
            $webpImage = $webpImage->mergeImageLayers(Imagick::LAYERMETHOD_OPTIMIZEPLUS);
        }

        $webpImage->stripImage();
        $webpImage->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $webpImage->setImageDepth(8);

        return $webpImage;
    }

    /**
     * Determine WEBP encoding method based on quality level
     * 
     * @param int $quality Image quality level (0-100)
     * @return int
     */
    private function getWebpMethod(int $quality): int
    {
        if ($quality <= 30) {
            return 6;
        } elseif ($quality <= 70) {
            return 5;
        }
        return 4;
    }

    /**
     * Process PNG
     *
     * Lossless at quality >= 95. An explicit quality below 95 reduces
     * the palette of opaque images (PNG8). Compression always uses
     * maximum zlib effort with adaptive filtering: weaker levels or a
     * fixed strategy made re-saved PNGs larger than the source.
     *
     * @param Imagick $image Image object
     * @param int $quality Quality level
     * @return Imagick Processed image
     */
    private function processPng(Imagick $image, int $quality): Imagick
    {
        $pngImage = clone $image;
        $pngImage->setImageFormat('PNG');
        $pngImage->stripImage();
        $pngImage->setImageDepth(8);

        $pngImage->setOption('png:include-chunk', 'none');
        $pngImage->setOption('png:compression-level', '9');
        $pngImage->setOption('png:compression-filter', '5');

        if (
            $quality < 95 &&
            !$pngImage->getImageAlphaChannel()
        ) {
            $colors = $this->calculateRealColors($quality, 256);

            if (
                $pngImage->getImageColors() < 1 ||
                $colors < $pngImage->getImageColors()
            ) {
                $pngImage->quantizeImage(
                    $colors,
                    Imagick::COLORSPACE_SRGB,
                    0,
                    true,
                    false
                );
            }

            $pngImage->setImageFormat('PNG8');
        }

        return $pngImage;
    }

    /**
     * Process JPEG image
     * 
     * @param Imagick $image Image object
     * @param int $quality Quality level
     * @return Imagick Processed image
     */
    private function processJpeg(Imagick $image, int $quality): Imagick
    {
        $jpegImage = clone $image;
        $jpegImage->setImageFormat('JPEG');
        $jpegImage->setImageCompressionQuality($quality);
        $jpegImage->setImageCompression(Imagick::COMPRESSION_JPEG);
        $jpegImage->stripImage();

        $jpegImage->setInterlaceScheme(Imagick::INTERLACE_NO);

        if ($quality < 70) {
            $jpegImage->setSamplingFactors(['2x2', '1x1', '1x1']);
        }

        $jpegImage->setImageColorspace(Imagick::COLORSPACE_SRGB);
        $jpegImage->setImageDepth(8);
        $jpegImage->setOption('jpeg:optimize-coding', 'true');

        return $jpegImage;
    }

    /**
     * Process BMP image
     * 
     * @param Imagick $image Image object
     * @return Imagick Processed image
     */
    private function processBmp(Imagick $image): Imagick
    {
        $bmpImage = clone $image;
        $bmpImage->setImageFormat('BMP');
        $bmpImage->setImageCompression(Imagick::COMPRESSION_RLE);
        $bmpImage->setImageDepth(8);

        if ($bmpImage->getImageType() === Imagick::IMGTYPE_TRUECOLOR) {
            $bmpImage->quantizeImage(
                256,
                Imagick::COLORSPACE_SRGB,
                0,
                false,
                false
            );
        }

        $bmpImage->stripImage();

        return $bmpImage;
    }

    /**
     * Resize canvas for single frame
     * 
     * @param Imagick $frame Image frame
     * @param int $width Canvas width
     * @param int $height Canvas height
     * @param string $position Position
     */
    private function resizeFrameCanvas(
        Imagick $frame,
        int $width,
        int $height,
        string $position
    ): void {
        $frameWidth = $frame->getImageWidth();
        $frameHeight = $frame->getImageHeight();

        list($x, $y) = $this->calculatePosition(
            $position,
            $width,
            $height,
            $frameWidth,
            $frameHeight
        );

        $background = in_array(
            $this->getExtension(),
            ['png', 'gif', 'webp'],
            true
        ) ? 'transparent' : 'black';

        $frame->setImageBackgroundColor(new ImagickPixel($background));

        $frame->extentImage(
            $width,
            $height,
            -(int) $x,
            -(int) $y
        );
    }
}
