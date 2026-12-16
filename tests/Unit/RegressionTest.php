<?php

declare(strict_types=1);

namespace Cleup\Pixie\Tests\Unit;

use Cleup\Pixie\Exceptions\ImageException;
use Cleup\Pixie\ImageManager;
use Cleup\Pixie\Formats\AnimatedGif;
use Cleup\Pixie\Formats\AnimatedWebp;
use PHPUnit\Framework\TestCase;

class RegressionTest extends TestCase
{
    private string $inputPath;
    private string $outputPath;

    protected function setUp(): void
    {
        $this->inputPath = TEST_INPUT_PATH;
        $this->outputPath = TEST_OUTPUT_PATH;

        foreach (['gd', 'imagick'] as $driver) {
            $dir = $this->outputPath . '/' . $driver;

            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }
    }

    /**
     * @return string[]
     */
    private function availableDrivers(): array
    {
        $drivers = [];

        if (extension_loaded('gd')) {
            $drivers[] = 'gd';
        }

        if (extension_loaded('imagick')) {
            $drivers[] = 'imagick';
        }

        if (empty($drivers)) {
            $this->markTestSkipped('No image driver available');
        }

        return $drivers;
    }

    private function out(string $name, string $driver = 'gd'): string
    {
        return $this->outputPath . '/' . $driver . '/' . $name;
    }

    public function testSaveToUnknownExtensionUsesLoadedFormat(): void
    {
        $src = $this->inputPath . '/' . TEST_IMAGE_PNG;

        if (!file_exists($src)) {
            $this->markTestSkipped('PNG fixture not found');
        }

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('atomic-write.tmp', $driver);
            $image = ImageManager::createFromPath($src, $driver);

            $this->assertTrue($image->save($out, 85));
            $this->assertFileExists($out);

            $info = getimagesize($out);
            $this->assertNotFalse($info);
            $this->assertSame(
                'image/png',
                $info['mime'],
                "Unknown path extension must fall back to loaded format ({$driver})"
            );
        }
    }

    public function testUntouchedStaticGifPassthrough(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not available');
        }

        $frame = imagecreatetruecolor(24, 18);
        $color = imagecolorallocate($frame, 40, 140, 220);
        imagefill($frame, 0, 0, $color);
        $src = $this->out('static-gif-source.gif');
        imagegif($frame, $src);

        $original = (string) file_get_contents($src);

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('static-gif-passthrough.gif', $driver);
            $image = ImageManager::createFromPath($src, $driver);

            $this->assertTrue($image->save($out));
            $this->assertSame(
                md5($original),
                md5_file($out),
                "Untouched static GIF must be stored byte-for-byte ({$driver})"
            );

            $modified = $this->out('static-gif-modified.gif', $driver);
            $this->assertTrue(
                ImageManager::createFromPath($src, $driver)
                    ->resize(12, 9)
                    ->save($modified)
            );
            $this->assertNotSame(
                md5($original),
                md5_file($modified),
                "Modified static GIF must be re-encoded ({$driver})"
            );
        }
    }

    public function testStripExifRemovesGifCommentAndForcesReencode(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not available');
        }

        $frames = [];
        $rects = [];

        foreach ([0, 1] as $index) {
            $frame = imagecreatetruecolor(16, 16);
            imagealphablending($frame, false);
            imagesavealpha($frame, true);
            imagefill(
                $frame,
                0,
                0,
                imagecolorallocatealpha($frame, 0, 0, 0, 127)
            );
            imagealphablending($frame, true);
            imagefilledrectangle(
                $frame,
                2 + $index * 4,
                2,
                10 + $index * 4,
                12,
                imagecolorallocate($frame, 200, 50 + $index * 50, 30)
            );
            $frames[] = $frame;
            $rects[] = ['left' => 0, 'top' => 0, 'disposal' => 1];
        }

        $gif = AnimatedGif::encode($frames, [5, 5], 0, 16, 16, $rects);
        $pos = strrpos($gif, ';');

        if ($pos === false) {
            $this->fail('Could not build test GIF');
        }

        $withComment = substr($gif, 0, $pos)
            . "\x21\xFE\x05HELLO\x00"
            . substr($gif, $pos);
        $src = $this->out('gif-with-comment.gif');
        file_put_contents($src, $withComment);

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('gif-stripped.gif', $driver);

            $this->assertTrue(
                ImageManager::createFromPath($src, $driver)
                    ->stripExif()
                    ->save($out)
            );
            $this->assertStringNotContainsString(
                'HELLO',
                (string) file_get_contents($out),
                "stripExif() must not restore original GIF via passthrough ({$driver})"
            );
            $this->assertNotSame(
                md5($withComment),
                md5_file($out),
                "stripExif() must re-encode modified GIF ({$driver})"
            );
        }
    }

    public function testStripExifPreservesAnimatedGifFrames(): void
    {
        $src = $this->inputPath . '/' . TEST_IMAGE_GIF_ANIMATED;

        if (!file_exists($src)) {
            $this->markTestSkipped('Animated GIF fixture not found');
        }

        $source = AnimatedGif::parse((string) file_get_contents($src));
        $this->assertNotNull($source);
        $sourceFrames = count($source['frames']);
        $this->assertGreaterThan(1, $sourceFrames);

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('animated-gif-stripped.gif', $driver);

            $this->assertTrue(
                ImageManager::createFromPath($src, $driver)
                    ->stripExif()
                    ->save($out)
            );

            $parsed = AnimatedGif::parse((string) file_get_contents($out));

            $this->assertNotNull(
                $parsed,
                "stripExif() must keep the GIF animatable ({$driver})"
            );
            $this->assertSame(
                $sourceFrames,
                count($parsed['frames']),
                "stripExif() must not drop animated GIF frames ({$driver})"
            );
        }
    }

    public function testExplicitQualityReencodesAnimatedWebp(): void
    {
        $src = $this->inputPath . '/' . TEST_IMAGE_WEBP_ANIMATED;

        if (!file_exists($src)) {
            $this->markTestSkipped('Animated WEBP fixture not found');
        }

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('animated-webp-quality.webp', $driver);
            $image = ImageManager::createFromPath($src, $driver);

            $this->assertTrue($image->save($out, 20));
            $this->assertFileExists($out);
            $this->assertNotSame(
                md5_file($src),
                md5_file($out),
                "Explicit quality must re-encode animated WEBP ({$driver})"
            );

            $parsed = AnimatedWebp::parse((string) file_get_contents($out));
            $this->assertNotNull($parsed);
            $this->assertGreaterThan(1, count($parsed['frames']));
            $this->assertSame($image->getWidth(), $parsed['width']);
            $this->assertSame($image->getHeight(), $parsed['height']);

            $reloaded = ImageManager::createFromPath($out, $driver);
            $this->assertTrue($reloaded->isAnimated());
            $this->assertSame($image->getWidth(), $reloaded->getWidth());
            $this->assertSame($image->getHeight(), $reloaded->getHeight());
        }
    }

    public function testAnimatedWebpEncoderPreservesAlphaDelaysAndLoop(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not available');
        }

        $makeFrame = static function (int $red, int $green, int $blue): \GdImage {
            $frame = imagecreatetruecolor(16, 16);
            imagealphablending($frame, false);
            imagesavealpha($frame, true);
            imagefill(
                $frame,
                0,
                0,
                imagecolorallocatealpha($frame, 0, 0, 0, 127)
            );
            imagefilledrectangle(
                $frame,
                4,
                4,
                11,
                11,
                imagecolorallocatealpha($frame, $red, $green, $blue, 0)
            );
            imagealphablending($frame, true);

            return $frame;
        };

        $data = AnimatedWebp::encode(
            [$makeFrame(255, 0, 0), $makeFrame(0, 0, 255)],
            [4, 8],
            3,
            16,
            16,
            80
        );

        $parsed = AnimatedWebp::parse($data);
        $this->assertNotNull($parsed);
        $this->assertSame(16, $parsed['width']);
        $this->assertSame(16, $parsed['height']);
        $this->assertSame(3, $parsed['loop']);
        $this->assertCount(2, $parsed['frames']);
        $this->assertSame(4, $parsed['frames'][0]['delay']);
        $this->assertSame(8, $parsed['frames'][1]['delay']);

        $first = AnimatedWebp::decodeFrame($parsed['frames'][0]);
        $this->assertNotNull($first);
        $this->assertSame(127, (imagecolorat($first, 0, 0) >> 24) & 127);
        $center = imagecolorat($first, 8, 8);
        $this->assertSame(0, ($center >> 24) & 127);
        $this->assertGreaterThan(240, ($center >> 16) & 255);
        $this->assertLessThan(15, ($center >> 8) & 255);
        $this->assertLessThan(15, $center & 255);
    }

    public function testImagickSaveCreatesMissingDirectory(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick extension not available');
        }

        $src = $this->inputPath . '/' . TEST_IMAGE_JPG;

        if (!file_exists($src)) {
            $this->markTestSkipped('JPEG fixture not found');
        }

        $base = $this->out('missing-' . uniqid('', true), 'imagick');
        $out = $base . '/nested/out.jpg';

        try {
            $image = ImageManager::createFromPath($src, 'imagick');
            $this->assertTrue($image->save($out, 85));
            $this->assertFileExists($out);
        } finally {
            if (is_file($out)) {
                @unlink($out);
            }
            if (is_dir($base . '/nested')) {
                @rmdir($base . '/nested');
            }
            if (is_dir($base)) {
                @rmdir($base);
            }
        }
    }

    public function testUpscaleFlagConsistentAcrossDriversAndHelpers(): void
    {
        $src = $this->inputPath . '/' . TEST_IMAGE_JPG;

        if (!file_exists($src)) {
            $this->markTestSkipped('JPEG fixture not found');
        }

        foreach ($this->availableDrivers() as $driver) {
            $image = ImageManager::createFromPath($src, $driver);
            $width = $image->getWidth();
            $height = $image->getHeight();

            $image->upscale(true);
            $this->assertTrue($image->isUpscale());
            $image->resize($width * 2, $height * 2);
            $this->assertGreaterThan($width, $image->getWidth());
            $this->assertGreaterThan($height, $image->getHeight());

            $byWidth = ImageManager::createFromPath($src, $driver)
                ->upscale(true)
                ->resizeToWidth($width * 2);
            $this->assertGreaterThan($width, $byWidth->getWidth());

            $byHeight = ImageManager::createFromPath($src, $driver)
                ->upscale(true)
                ->resizeToHeight($height * 2);
            $this->assertGreaterThan($height, $byHeight->getHeight());

            $fitted = ImageManager::createFromPath($src, $driver)
                ->upscale(true)
                ->fit($width * 2, $height * 2);
            $this->assertGreaterThan($width, $fitted->getWidth());
        }
    }

    public function testInvalidFormatAndFlipModeRejectedConsistently(): void
    {
        $src = $this->inputPath . '/' . TEST_IMAGE_JPG;

        if (!file_exists($src)) {
            $this->markTestSkipped('JPEG fixture not found');
        }

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('unsupported-format.out', $driver);
            $image = ImageManager::createFromPath($src, $driver);

            try {
                $image->save($out, null, 'unsupported');
                $this->fail("Unsupported format must throw ({$driver})");
            } catch (ImageException $e) {
                $this->assertStringContainsString(
                    'Unsupported image format',
                    $e->getMessage(),
                    "Unexpected error for unsupported format ({$driver})"
                );
            }

            try {
                ImageManager::createFromPath($src, $driver)->flip('diagonal');
                $this->fail("Invalid flip mode must throw ({$driver})");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid flip mode', $e->getMessage());
            }
        }
    }

    public function testGifsicleLossyCanBeReset(): void
    {
        $src = $this->inputPath . '/' . TEST_IMAGE_JPG;

        if (!file_exists($src)) {
            $this->markTestSkipped('JPEG fixture not found');
        }

        $image = ImageManager::createFromPath($src);

        if (!$image->isAvailableGifsicle()) {
            $this->markTestSkipped('Gifsicle is not installed');
        }

        $image->setGifsicleLossy(25);
        $this->assertSame(25, $image->getGifsicleLossy());
        $image->setGifsicleLossy(0);
        $this->assertSame(0, $image->getGifsicleLossy());
    }
}
