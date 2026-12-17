<?php

declare(strict_types=1);

namespace Cleup\Pixie\Tests\Unit;

use Cleup\Pixie\Formats\AnimatedGif;
use Cleup\Pixie\Formats\AnimatedWebp;
use Cleup\Pixie\Image;
use Cleup\Pixie\ImageManager;
use GdImage;
use PHPUnit\Framework\TestCase;

/**
 * Real-world tests for animation, GIF optimization and format quality
 */
class AnimatedFormatsTest extends TestCase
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
     * Available image drivers
     *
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

    private function animatedGifPath(): string
    {
        $path = $this->inputPath . '/' . TEST_IMAGE_GIF_ANIMATED;

        if (!file_exists($path)) {
            $this->markTestSkipped('Animated GIF not found');
        }

        return $path;
    }

    private function animatedWebpPath(): string
    {
        $path = $this->inputPath . '/' . TEST_IMAGE_WEBP_ANIMATED;

        if (!file_exists($path)) {
            $this->markTestSkipped('Animated WEBP not found');
        }

        return $path;
    }

    private function out(string $name, string $driver = 'gd'): string
    {
        return $this->outputPath . '/' . $driver . '/' . $name;
    }

    /**
     * Build a small 2-frame GIF with transparency and disposal 2
     */
    private function makeSyntheticGif(): string
    {
        $f1 = imagecreate(60, 40);
        $bg1 = imagecolorallocate($f1, 254, 0, 254);
        imagecolortransparent($f1, $bg1);
        imagefilledrectangle(
            $f1,
            5,
            5,
            30,
            30,
            imagecolorallocate($f1, 255, 0, 0)
        );

        $f2 = imagecreate(60, 40);
        $bg2 = imagecolorallocate($f2, 254, 0, 254);
        imagecolortransparent($f2, $bg2);
        imagefilledrectangle(
            $f2,
            20,
            10,
            50,
            35,
            imagecolorallocate($f2, 0, 200, 0)
        );

        return AnimatedGif::encode(
            [$f1, $f2],
            [5, 7],
            0,
            60,
            40,
            [
                ['left' => 0, 'top' => 0, 'disposal' => 2],
                ['left' => 0, 'top' => 0, 'disposal' => 2],
            ]
        );
    }

    /**
     * Composite parsed frames the way a browser would
     *
     * @return GdImage[]
     */
    private function composite(array $parsed, int $limit): array
    {
        $w = $parsed['width'];
        $h = $parsed['height'];
        $acc = imagecreatetruecolor($w, $h);
        imagealphablending($acc, false);
        imagefill($acc, 0, 0, imagecolorallocatealpha($acc, 0, 0, 0, 127));
        $snaps = [];

        foreach (array_slice($parsed['frames'], 0, $limit) as $f) {
            imagealphablending($acc, true);
            $d = AnimatedGif::decodeFrame($f, $parsed['globalColorTable']);

            if ($d !== null) {
                imagecopy(
                    $acc,
                    $d,
                    $f['left'],
                    $f['top'],
                    0,
                    0,
                    $f['width'],
                    $f['height']
                );
            }

            $snap = imagecreatetruecolor($w, $h);
            imagealphablending($snap, false);
            imagefilledrectangle(
                $snap,
                0,
                0,
                $w - 1,
                $h - 1,
                imagecolorallocatealpha($snap, 0, 0, 0, 127)
            );
            imagecopy($snap, $acc, 0, 0, 0, 0, $w, $h);
            $snaps[] = $snap;

            if ($f['disposal'] === 2) {
                imagefilledrectangle(
                    $acc,
                    $f['left'],
                    $f['top'],
                    $f['left'] + $f['width'] - 1,
                    $f['top'] + $f['height'] - 1,
                    imagecolorallocatealpha($acc, 0, 0, 0, 127)
                );
            }
        }

        return $snaps;
    }

    public function testAnimatedGifDefaultSaveIsOptimized(): void
    {
        $src = $this->animatedGifPath();

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('default-quality.gif', $driver);

            $this->assertTrue(
                ImageManager::createFromPath($src, $driver)->save($out)
            );
            $this->assertLessThanOrEqual(
                filesize($src),
                filesize($out),
                "Default GIF save must not exceed the source ({$driver})"
            );

            $reloaded = new Image($driver);
            $reloaded->load($out);
            $this->assertTrue(
                $reloaded->isAnimated(),
                "Default GIF save must keep animation ({$driver})"
            );
        }
    }

    /**
     * GIF quality only bounds the palette, so low-color animations
     * may produce identical sizes at different quality levels
     */
    public function testAnimatedGifCompressionMonotonic(): void
    {
        $src = $this->animatedGifPath();

        foreach ($this->availableDrivers() as $driver) {
            $sizes = [];

            foreach ([50, 80, 95] as $q) {
                $out = $this->out("quality-{$q}.gif", $driver);
                $this->assertTrue(
                    ImageManager::createFromPath($src, $driver)
                        ->save($out, $q)
                );
                $sizes[$q] = filesize($out);
            }

            $this->assertLessThanOrEqual(
                $sizes[80],
                $sizes[50],
                "Lower quality must not produce a bigger file ({$driver})"
            );
            $this->assertLessThanOrEqual(
                $sizes[95],
                $sizes[80],
                "Lower quality must not produce a bigger file ({$driver})"
            );
        }
    }

    public function testAnimatedGifStructurePreservedAfterCompression(): void
    {
        $src = $this->animatedGifPath();

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('structure.gif', $driver);

            $this->assertTrue(
                ImageManager::createFromPath($src, $driver)->save($out, 80)
            );

            $original = AnimatedGif::parse((string) file_get_contents($src));
            $result = AnimatedGif::parse((string) file_get_contents($out));

            $this->assertNotNull($result);
            $this->assertCount(
                count($original['frames']),
                $result['frames'],
                "Frame count must be preserved ({$driver})"
            );
            $this->assertSame(
                $original['loop'],
                $result['loop'],
                "Loop count must be preserved ({$driver})"
            );

            foreach ($original['frames'] as $i => $frame) {
                $this->assertSame(
                    $frame['delay'],
                    $result['frames'][$i]['delay'],
                    "Frame {$i} delay must be preserved ({$driver})"
                );
            }
        }
    }

    public function testAnimatedGifCompressionIsVisuallyLosslessStructure(): void
    {
        $synthetic = $this->makeSyntheticGif();

        foreach ($this->availableDrivers() as $driver) {
            $in = $this->out('synthetic-src.gif', $driver);
            file_put_contents($in, $synthetic);

            $out = $this->out('synthetic-re.gif', $driver);
            $this->assertTrue(
                ImageManager::createFromPath($in, $driver)->save($out, 95)
            );

            $original = AnimatedGif::parse($synthetic);
            $result = AnimatedGif::parse((string) file_get_contents($out));

            $this->assertNotNull($result);
            $this->assertCount(2, $result['frames']);

            $a = $this->composite($original, 2);
            $b = $this->composite($result, 2);

            foreach ($a as $i => $snap) {
                for ($y = 0; $y < 40; $y++) {
                    for ($x = 0; $x < 60; $x++) {
                        $pa = imagecolorat($snap, $x, $y);
                        $pb = imagecolorat($b[$i], $x, $y);
                        $ta = (($pa >> 24) & 0x7F) >= 120;
                        $tb = (($pb >> 24) & 0x7F) >= 120;

                        $this->assertSame(
                            $ta,
                            $tb,
                            "Frame {$i} transparency mismatch at {$x},{$y} ({$driver})"
                        );

                        if (!$ta) {
                            $this->assertSame(
                                $pa & 0xFFFFFF,
                                $pb & 0xFFFFFF,
                                "Frame {$i} color mismatch at {$x},{$y} ({$driver})"
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Re-encoding a blue-rich animated GIF preserves colors
     */
    public function testBlueToneAnimatedGifReencodePreservesColors(): void
    {
        $width = 40;
        $height = 30;
        $frames = [];

        foreach ([0, 1] as $frameIndex) {
            $frame = imagecreatetruecolor($width, $height);

            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    imagesetpixel(
                        $frame,
                        $x,
                        $y,
                        imagecolorallocate(
                            $frame,
                            10 + ($x % 10) * 10,
                            20 + ($y % 10) * 10,
                            90 + ($x % 10) * 5 + ($y % 10) * 5 +
                                $frameIndex * 5
                        )
                    );
                }
            }

            $frames[] = $frame;
        }

        $source = AnimatedGif::encode(
            $frames,
            [5, 5],
            0,
            $width,
            $height,
            [
                ['left' => 0, 'top' => 0, 'disposal' => 1],
                ['left' => 0, 'top' => 0, 'disposal' => 1],
            ]
        );

        foreach ($frames as $frame) {
            if (PHP_VERSION_ID < 80500) {
                call_user_func('imagedestroy', $frame);
            }
        }

        $expected = $this->composite(AnimatedGif::parse($source), 2);

        foreach ($this->availableDrivers() as $driver) {
            $in = $this->out('blue-tone-src.gif', $driver);
            $out = $this->out('blue-tone-reencoded.gif', $driver);
            file_put_contents($in, $source);

            $this->assertTrue(
                ImageManager::createFromPath($in, $driver)->save($out, 95)
            );

            $parsed = AnimatedGif::parse(
                (string) file_get_contents($out)
            );
            $this->assertNotNull($parsed);
            $this->assertCount(2, $parsed['frames']);

            $actual = $this->composite($parsed, 2);

            foreach ($expected as $i => $snap) {
                for ($y = 0; $y < $height; $y++) {
                    for ($x = 0; $x < $width; $x++) {
                        $pa = imagecolorat($snap, $x, $y);
                        $pb = imagecolorat($actual[$i], $x, $y);

                        foreach ([16, 8, 0] as $shift) {
                            $ca = ($pa >> $shift) & 0xFF;
                            $cb = ($pb >> $shift) & 0xFF;

                            $this->assertLessThanOrEqual(
                                16,
                                abs($ca - $cb),
                                "Frame {$i} channel {$shift} changed at " .
                                    "{$x},{$y} ({$driver})"
                            );
                        }
                    }
                }
            }
        }
    }

    public function testAnimatedGifOperationsPreserveAnimation(): void
    {
        $src = $this->animatedGifPath();

        $cases = [
            'resize' => function (Image $image): void {
                $image->resizeToWidth(200);
            },
            'crop' => function (Image $image): void {
                $image->crop(0, 0, 300, 300);
            },
            'flip' => function (Image $image): void {
                $image->flipHorizontal();
            },
            'rotate' => function (Image $image): void {
                $image->rotate(90);
            },
        ];

        foreach ($this->availableDrivers() as $driver) {
            foreach ($cases as $name => $operation) {
                $out = $this->out("op-{$name}.gif", $driver);
                $image = ImageManager::createFromPath($src, $driver);
                $operation($image);
                $this->assertTrue(
                    $image->save($out, 80),
                    "{$name} must save ({$driver})"
                );

                $reloaded = ImageManager::createFromPath($out, $driver);
                $this->assertTrue(
                    $reloaded->isAnimated(),
                    "{$name} must keep the animation ({$driver})"
                );
                $this->assertGreaterThan(1, count(
                    AnimatedGif::parse((string) file_get_contents($out))['frames']
                ));
            }
        }
    }

    public function testAnimatedWebpDetectedAndProcessedByGd(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not available');
        }

        $src = $this->animatedWebpPath();
        $bytes = (string) file_get_contents($src);

        $this->assertSame('RIFF', substr($bytes, 0, 4));
        $this->assertSame('WEBP', substr($bytes, 8, 4));
        $this->assertNotFalse(strpos($bytes, 'ANIM'));

        $image = (new Image('gd'));
        $image->load($src);

        $this->assertTrue($image->isAnimated());
        $this->assertSame(400, $image->getWidth());
        $this->assertSame(400, $image->getHeight());
    }

    public function testAnimatedWebpGdPassthroughIsByteIdentical(): void
    {
        $src = $this->animatedWebpPath();

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('webp-passthrough.webp', $driver);

            $image = ImageManager::createFromPath($src, $driver);
            $this->assertTrue($image->save($out));
            $this->assertFileExists($out);
            $this->assertSame(
                md5((string) file_get_contents($src)),
                md5((string) file_get_contents($out)),
                "Unmodified animated WEBP must be stored byte-for-byte ({$driver})"
            );
        }
    }

    public function testAnimatedWebpConvertsToAnimatedGif(): void
    {
        $src = $this->animatedWebpPath();

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('webp-to-gif.gif', $driver);

            $image = ImageManager::createFromPath($src, $driver);
            $this->assertTrue($image->save($out, 85));
            $this->assertFileExists($out);

            $gif = ImageManager::createFromPath($out, $driver);
            $this->assertTrue($gif->isAnimated());
            $this->assertSame(400, $gif->getWidth());
            $this->assertSame(400, $gif->getHeight());

            $this->assertLessThan(
                400 * 400 * count(AnimatedGif::parse(
                    (string) file_get_contents($out)
                )['frames']) / 8,
                filesize($out),
                "Animated WEBP to GIF must stay delta-optimized ({$driver})"
            );
        }
    }

    public function testAnimatedWebpResizeThenGif(): void
    {
        $src = $this->animatedWebpPath();

        foreach ($this->availableDrivers() as $driver) {
            $out = $this->out('webp-resized.gif', $driver);

            $image = ImageManager::createFromPath($src, $driver);
            $image->resize(200, 200);
            $this->assertTrue($image->save($out, 85));
            $this->assertFileExists($out);

            $gif = ImageManager::createFromPath($out, $driver);
            $this->assertTrue($gif->isAnimated());
            $this->assertSame(200, $gif->getWidth());
            $this->assertSame(200, $gif->getHeight());
        }
    }

    public function testAnimatedWebpGdModifiedWebpEncoded(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not available');
        }

        $src = $this->animatedWebpPath();
        $out = $this->out('webp-modified.webp', 'gd');

        $image = ImageManager::createFromPath($src, 'gd');
        $image->resize(200, 200);

        $this->assertTrue($image->save($out, 85));
        $this->assertFileExists($out);

        $parsed = AnimatedWebp::parse((string) file_get_contents($out));
        $this->assertNotNull($parsed);
        $this->assertSame(200, $parsed['width']);
        $this->assertSame(200, $parsed['height']);
        $this->assertGreaterThan(1, count($parsed['frames']));

        $reloaded = ImageManager::createFromPath($out, 'gd');
        $this->assertTrue($reloaded->isAnimated());
        $this->assertSame(200, $reloaded->getWidth());
        $this->assertSame(200, $reloaded->getHeight());

        $string = $image->toString('webp', 60);
        $parsedString = AnimatedWebp::parse($string);
        $this->assertNotNull($parsedString);
        $this->assertGreaterThan(1, count($parsedString['frames']));
    }

    public function testAnimatedWebpContainerMetadata(): void
    {
        $src = $this->animatedWebpPath();
        $parsed = AnimatedWebp::parse(
            (string) file_get_contents($src)
        );

        $this->assertNotNull($parsed);
        $this->assertSame(400, $parsed['width']);
        $this->assertSame(400, $parsed['height']);
        $this->assertGreaterThan(1, count($parsed['frames']));

        foreach ($parsed['frames'] as $frame) {
            $this->assertGreaterThan(0, $frame['delay']);
            $this->assertGreaterThan(0, $frame['width']);
            $this->assertGreaterThan(0, $frame['height']);
            $this->assertTrue($frame['left'] < $parsed['width']);
            $this->assertTrue($frame['top'] < $parsed['height']);
        }
    }

    public function testAnimatedWebpNotTreatedAsStaticByAutoDriver(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick extension not available');
        }

        $src = $this->animatedWebpPath();
        $image = ImageManager::createFromPath($src);

        $this->assertSame(
            'webp',
            $image->getExtension(),
            'Animated WEBP must keep its format'
        );
        $this->assertSame(400, $image->getWidth());
    }

    public function testAnimatedWebpOnImagick(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick extension not available');
        }

        $src = $this->animatedWebpPath();
        $image = new Image('imagick');
        $image->load($src);

        $this->assertTrue($image->isAnimated());
        $this->assertSame(400, $image->getWidth());
        $this->assertSame(400, $image->getHeight());

        $out = $this->out('animated-webp.webp', 'imagick');
        $this->assertTrue(
            $image->resizeToWidth(200)->save($out, 80)
        );

        $reloaded = new Image('imagick');
        $reloaded->load($out);
        $this->assertTrue(
            $reloaded->isAnimated(),
            'Resized animated WEBP must stay animated'
        );
        $this->assertSame(200, $reloaded->getWidth());

        $string = $image->toString('webp', 80);
        $this->assertNotEmpty($string);
        $this->assertSame('WEBP', substr($string, 8, 4));
    }

    public function testGifStringRoundTrip(): void
    {
        $src = $this->animatedGifPath();

        foreach ($this->availableDrivers() as $driver) {
            $data = ImageManager::createFromPath($src, $driver)->toString();

            $this->assertLessThanOrEqual(
                filesize($src),
                strlen($data),
                "String output must not exceed the source ({$driver})"
            );
            $this->assertSame('GIF', substr($data, 0, 3));

            $out = $this->out('from-string.gif', $driver);
            $image = ImageManager::createFromString($data, $driver);
            $this->assertTrue($image->save($out));
            $this->assertLessThanOrEqual(
                strlen($data),
                filesize($out),
                "String round trip must not grow the file ({$driver})"
            );

            $reloaded = new Image($driver);
            $reloaded->load($out);
            $this->assertTrue(
                $reloaded->isAnimated(),
                "String round trip must keep animation ({$driver})"
            );
        }
    }

    public function testPngQualityNeverLosesPixels(): void
    {
        $src = $this->inputPath . '/' . TEST_IMAGE_PNG;

        if (!file_exists($src)) {
            $this->markTestSkipped('Test PNG not found');
        }

        $original = imagecreatefrompng($src);

        foreach ($this->availableDrivers() as $driver) {
            foreach ([10, 85, 100] as $q) {
                $out = $this->out("png-q{$q}.png", $driver);
                $this->assertTrue(
                    ImageManager::createFromPath($src, $driver)
                        ->save($out, $q)
                );

                $saved = imagecreatefrompng($out);

                for ($y = 0; $y < imagesy($original); $y += 2) {
                    for ($x = 0; $x < imagesx($original); $x += 2) {
                        $this->assertSame(
                            imagecolorat($original, $x, $y),
                            imagecolorat($saved, $x, $y),
                            "PNG must stay lossless at quality {$q} ({$driver})"
                        );
                    }
                }
            }
        }
    }

    public function testStaticFormatsStillWork(): void
    {
        foreach ($this->availableDrivers() as $driver) {
            foreach (
                [
                    'TEST_IMAGE_GIF' => 'gif',
                    'TEST_IMAGE_PNG' => 'png',
                    'TEST_IMAGE_JPG' => 'jpg',
                    'TEST_IMAGE_WEBP' => 'webp',
                    'TEST_IMAGE_BMP' => 'bmp',
                ] as $const => $ext
            ) {
                if (!defined($const)) {
                    continue;
                }

                $src = $this->inputPath . '/' . constant($const);

                if (!file_exists($src)) {
                    continue;
                }

                $out = $this->out("static.{$ext}", $driver);
                $image = ImageManager::createFromPath($src, $driver);

                $this->assertFalse($image->isAnimated());
                $this->assertTrue($image->save($out, 85));
                $this->assertFileExists($out);
                $this->assertGreaterThan(0, filesize($out));

                $reloaded = ImageManager::createFromPath($out, $driver);
                $this->assertFalse($reloaded->isAnimated());
            }
        }
    }

    /**
     * Render frames of a GIF the way a browser would: draw each
     * frame onto a canvas and apply its disposal method
     */
    private function renderGifFrames(string $path): array
    {
        $driver = ImageManager::createFromPath($path, 'gd')->getDriver();
        $ref = new \ReflectionClass($driver);
        $gifProp = $ref->getProperty('gif');
        $draw = $ref->getMethod('drawRawFrame');
        $canvasM = $ref->getMethod('createTransparentCanvas');

        $gif = $gifProp->getValue($driver);
        $w = $driver->getWidth();
        $h = $driver->getHeight();
        $canvas = $canvasM->invoke($driver, $w, $h);
        $frames = [];

        foreach ($gif['frames'] as $i => $raw) {
            $frames[] = $draw->invoke(
                $driver,
                $canvas,
                $raw,
                $gif['rects'][$i]
            );
        }

        return [$frames, $w, $h];
    }

    private function compareFrames($a, $b, int $w, int $h): int
    {
        $bad = 0;

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $pa = imagecolorat($a, $x, $y);
                $pb = imagecolorat($b, $x, $y);
                $aa = ($pa >> 24) & 0x7F;
                $ab = ($pb >> 24) & 0x7F;

                if (($aa < 120) !== ($ab < 120)) {
                    $bad++;
                    continue;
                }

                if ($aa < 120) {
                    $dr = abs(($pa >> 16 & 0xFF) - ($pb >> 16 & 0xFF));
                    $dg = abs(($pa >> 8 & 0xFF) - ($pb >> 8 & 0xFF));
                    $db = abs(($pa & 0xFF) - ($pb & 0xFF));

                    if (max($dr, $dg, $db) > 16) {
                        $bad++;
                    }
                }
            }
        }

        return $bad;
    }

    /**
     * Random GIF round trips preserve rendering (GD only; the frame
     * renderer inspects GD internals)
     */
    public function testRandomGifRoundTripsPreserveRendering(): void
    {
        mt_srand(20240601);
        $palette = [
            0xFF0000,
            0x00FF00,
            0x0000FF,
            0xFFFF00,
            0xFF00FF,
            0x00FFFF,
            0xFFFFFF,
            0x000000,
        ];
        $driver = 'gd';

        for ($t = 0; $t < 6; $t++) {
            $w = mt_rand(30, 60);
            $h = mt_rand(20, 45);
            $n = mt_rand(2, 4);
            $frames = [];
            $rects = [];
            $truth = [];

            $canvas = imagecreatetruecolor($w, $h);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill(
                $canvas,
                0,
                0,
                imagecolorallocatealpha($canvas, 0, 0, 0, 127)
            );
            imagealphablending($canvas, true);

            for ($i = 0; $i < $n; $i++) {
                $rw = mt_rand(5, max(5, (int) ($w * 0.8)));
                $rh = mt_rand(4, max(4, (int) ($h * 0.8)));
                $rx = mt_rand(0, $w - $rw);
                $ry = mt_rand(0, $h - $rh);
                $disposal = mt_rand(0, 3);

                $restore = null;

                if ($disposal === 3) {
                    $restore = imagecreatetruecolor($w, $h);
                    imagealphablending($restore, false);
                    imagesavealpha($restore, true);
                    imagecopy($restore, $canvas, 0, 0, 0, 0, $w, $h);
                    imagealphablending($restore, true);
                }

                $img = imagecreatetruecolor($rw, $rh);
                imagealphablending($img, false);
                imagesavealpha($img, true);
                imagefill(
                    $img,
                    0,
                    0,
                    imagecolorallocatealpha($img, 0, 0, 0, 127)
                );
                imagealphablending($img, true);

                for ($y = 0; $y < $rh; $y++) {
                    for ($x = 0; $x < $rw; $x++) {
                        if (mt_rand(0, 9) < 2) {
                            continue;
                        }

                        imagesetpixel(
                            $img,
                            $x,
                            $y,
                            $palette[mt_rand(0, 7)]
                        );
                    }
                }

                imagecopy($canvas, $img, $rx, $ry, 0, 0, $rw, $rh);
                $snap = imagecreatetruecolor($w, $h);
                imagealphablending($snap, false);
                imagesavealpha($snap, true);
                imagecopy($snap, $canvas, 0, 0, 0, 0, $w, $h);
                imagealphablending($snap, true);
                $truth[] = $snap;

                if ($disposal === 2) {
                    imagealphablending($canvas, false);
                    imagefilledrectangle(
                        $canvas,
                        $rx,
                        $ry,
                        $rx + $rw - 1,
                        $ry + $rh - 1,
                        imagecolorallocatealpha($canvas, 0, 0, 0, 127)
                    );
                    imagealphablending($canvas, true);
                } elseif ($disposal === 3) {
                    imagealphablending($canvas, false);
                    imagecopy($canvas, $restore, 0, 0, 0, 0, $w, $h);
                    imagealphablending($canvas, true);
                    if (PHP_VERSION_ID < 80500) {
                        call_user_func('imagedestroy', $restore);
                    }
                }

                $frames[] = $img;
                $rects[] = [
                    'left' => $rx,
                    'top' => $ry,
                    'width' => $rw,
                    'height' => $rh,
                    'disposal' => $disposal,
                ];
            }

            $src = $this->out("fuzz-{$t}-src.gif");
            file_put_contents(
                $src,
                AnimatedGif::encode($frames, [5, 5, 5, 5, 5, 5], 0, $w, $h, $rects)
            );

            foreach ($frames as $frame) {
                if (PHP_VERSION_ID < 80500) {
                    call_user_func('imagedestroy', $frame);
                }
            }

            if (PHP_VERSION_ID < 80500) {
                call_user_func('imagedestroy', $canvas);
            }

            $out = $this->out("fuzz-{$t}-out.gif", 'gd');
            $image = ImageManager::createFromPath($src, 'gd');
            $this->assertTrue($image->save($out, 95));
            $this->assertFileExists($out);

            [$srcFrames] = $this->renderGifFrames($src);
            [$outFrames, $ow, $oh] = $this->renderGifFrames($out);

            $this->assertSame(count($truth), count($outFrames));

            foreach ($truth as $i => $snap) {
                $bad = $this->compareFrames(
                    $snap,
                    $outFrames[$i],
                    $ow,
                    $oh
                );
                $this->assertSame(
                    0,
                    $bad,
                    "Fuzz trial {$t} frame {$i}: {$bad} bad pixels"
                );
            }
        }
    }
}
