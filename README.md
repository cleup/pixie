# Pixie - Modern PHP Image Manipulation Library

A powerful, flexible, and easy-to-use image manipulation library for PHP with support for both GD and Imagick drivers. Perfect for handling image processing tasks with excellent quality preservation and animation support.

## Features

- Dual Driver Support - Choose between GD or Imagick based on your needs
- Unified API - Identical method signatures and behavior on both drivers: write your code once and switch drivers (or let auto-detection decide) without changing a single line of image-processing logic
- Animation Support - Full animated GIF and animated WebP support on both GD and Imagick drivers
- High Quality - Excellent quality preservation with optimized algorithms
- Multiple Formats - JPEG, PNG, GIF, WebP and BMP on both drivers
- Multiple Operations - Resize, crop, rotate, flip, filters, and more
- Transparency Support - Full alpha channel support for PNG and GIF
- Performance Optimized - Efficient memory usage and processing

## Installation

```bash
composer require cleup/pixie
```

## Requirements

- PHP 8.1 or higher
- GD extension (for GD driver)
- Imagick extension (for Imagick driver - recommended for advanced features)

Gifsicle is **optional**: animated GIFs are processed natively on both drivers. If Gifsicle is installed and enabled with `useGifsicle()`, it is used as an additional optimization pass for GIF output.

```bash
#  Ubuntu
sudo apt-get install gifsicle

# Centos
sudo yum install gifsicle
```

## Quick Start

#### Using ImageManager (Recommended)

```php
<?php
use Cleup\Pixie\ImageManager;

// Create from file with auto driver detection
$image = ImageManager::createFromPath('input.jpg');

// To optimize GIF performance, use Gifsicle
$image
    // Gifsicle will be available if installed
    ->useGifsicle()
    // If you want to get a minimum file size, you can select a value from 1 to 100.
    // The higher this value, the smaller the file size will be, but the frame quality may deteriorate.
    ->setGifsicleLossy(80);

// Allow upscaling - we do not recommend enabling it without need.
$image->upscale(true); // Default = false

// Resize and save
$image->resize(800, 600)
      ->save('output.jpg', 90);


// Create thumbnail
$image->fit(200, 200)
      ->greyscale()
      ->save('/path/to/thumbnail.jpg');
```

### Using Image Class Directly

```php
<?php

use Cleup\Pixie\Image;

// With specific driver
$image = new Image('imagick'); // or 'gd'
$image->load('input.png')
      ->resize(400, 300)
      ->save('/path/to/output.webp', 85, 'webp');
```

### Driver Comparison

##### GD Driver

- ✅ Built-in PHP extension
- ✅ Good performance for basic operations
- ✅ Lower memory usage
- ✅ Native animated GIF support (no external tools required)
- ✅ Animated WebP support via the built-in pure PHP container (no external tools required)
- ❌ Lower quality for some operations

##### Imagick Driver (Recommended)

- ✅ Excellent quality output
- ✅ Full animated GIF support
- ✅ Animated WebP support
- ✅ Advanced image processing features
- ❌ Requires separate extension
- ❌ Higher memory usage

For most production applications, especially those that require animated WebP or high-quality data output, we recommend using the Imagick driver. If Gifsicle is installed, enabling it with `useGifsicle()` adds an extra GIF optimization pass on top of the built-in processing on both drivers.

### Unified API

Both drivers implement the same `DriverInterface`, and `Image` exposes one identical set of methods no matter which driver is active. Driver selection happens only at creation time (explicitly or via `'auto'` detection) — everything after that (resize, crop, filters, saving, animations) behaves the same:

```php
// The exact same code works with any driver
$manager = 'gd' === getenv('IMAGE_DRIVER') ? 'gd' : 'imagick';

$image = ImageManager::createFromPath('photo.bmp', $manager)
    ->resize(800, 600)
    ->sharpen(1)
    ->save('photo.png', 90);
```

You can switch drivers per call, per environment or per server without touching the processing code. Where a capability differs (for example Gifsicle optimization), the library degrades gracefully instead of changing the API.

## Basic Usage

### Loading Images

```php
// From file
$image = ImageManager::createFromPath('/path/to/photo.jpg');

// From binary data
$data = file_get_contents('/path/to/photo.jpg');
$image = ImageManager::createFromString($data);

// From URL (with error handling)
try {
    // ✅ Correct
    $image = ImageManager::createFromString(
        file_get_contents('https://example.com/image.jpg')
    );

    // ❌ Incorrect
    $image = ImageManager::createFromPath('https://example.com/image.jpg');
} catch (Cleup\Pixie\Exceptions\ImageException $e) {
    echo "Error loading image: " . $e->getMessage();
}
```

### Saving Images

```php
// Save with default quality
$image->save('output.jpg');

// Save with specific quality and format
$image->save('output.webp', 85, 'webp');

// BMP is lossless: quality is ignored
$image->save('output.bmp');

// Output directly to browser
$image->output('jpeg', 90);

// Get as binary string
$binaryData = $image->toString('png', 100);
```

### Quality Across Formats

The `quality` value (0-100) means the same thing for every format:

| Format | Meaning |
| --- | --- |
| JPEG / WEBP | Encoder quality, passed directly (80 ≈ visually good) |
| PNG | Lossless at 95+ — pixels are never altered. Quality below 95 enables palette optimization |
| GIF | Palette budget on a quadratic scale: 100 → 256 colors, 80 → ~164, 50 → ~64, 25 → ~16 |
| BMP | Lossless — quality is ignored, pixels are never altered |

For animated GIFs, frames are additionally diff-encoded (unchanged pixels
become transparent, frames are cropped to the changed region), which keeps
output size close to `gifsicle -O2` without any external tools. Passing
`null` quality for an unmodified GIF stores the original bytes as-is.

GIF quality only limits the palette, so files that already use fewer colors
than the requested budget may not shrink. Gifsicle's `--lossy` mode changes
pixel data itself, so its output size keeps changing even for low-color GIFs.

## Image Operations

### Resizing

```php
// Basic resize
$image->resize(800, 600);

// Resize with aspect ratio preservation (default)
$image->resize(800, 600, true);

// Resize to specific width/height
$image->resizeToWidth(400);
$image->resizeToHeight(300);

// Scale by ratio
$image->scale(0.5); // 50% scale

// Fit within dimensions
$image->resizeToFit(1024, 768);

// Fill dimensions (crop to fit)
$image->resizeToFill(200, 200);
```

### Cropping

```php
// Crop with coordinates
$image->crop(100, 100, 400, 300);

// Fit and crop to exact dimensions
$image->fit(300, 300);
```

### Transformations

```php
// Rotation
$image->rotate(45); // 45 degrees
$image->rotate(90, '#FFFFFF'); // With background color

// Flipping
$image->flip('horizontal');
$image->flipHorizontal();
$image->flipVertical();

// Canvas operations
$image->resizeCanvas(1000, 800, 'center');
```

### Filters and Effects

```php
// Basic filters
$image->blur(2);
$image->sharpen(1);
$image->brightness(20);
$image->contrast(10);
$image->gamma(1.2);

// Color effects
$image->greyscale();
$image->sepia();
$image->colorize(50, -20, 30);
$image->pixelate(10);
$image->invert();
```

### Utility Methods

```php
// Get image information
$width = $image->getWidth();
$height = $image->getHeight();
$ratio = $image->getAspectRatio();
$extension = $image->getExtension();
$isAnimated = $image->isAnimated();

// Get driver instance
$driver = $image->getDriver();
```

## Error Handling

```php
use Cleup\Pixie\Exceptions\ImageException;
use Cleup\Pixie\Exceptions\DriverException;

try {
    $image = ImageManager::createFromPath('nonexistent.jpg');
    $image->resize(100, 100)->save('output.jpg');
} catch (ImageException $e) {
    echo "Image error: " . $e->getMessage();
} catch (DriverException $e) {
    echo "Driver error: " . $e->getMessage();
} catch (Exception $e) {
    echo "General error: " . $e->getMessage();
}
```

## API Reference

### ImageManager Static Methods

- `createFromPath(string $path, string $driver = 'auto'): Image`
- `createFromString(string $data, string $driver = 'auto'): Image`
- `getInfo(string $path): array`
- `isSupportedFormat(string $path): bool`
- `getMimeType(string $path): string`
- `getAvailableDrivers(): array`
- `isDriverAvailable(string $driver): bool`
- `getRecommendedDriver(): string`

### Image Instance Methods

#### Loading & Saving

- `load(string $path): self`
- `loadFromString(string $data): self`
- `save(string $path, ?int $quality = null, ?string $format = null): bool`
- `toString(?string $format = null, ?int $quality = null): string`
- `output(?string $format = null, ?int $quality = null): void`

#### Information

- `getWidth(): int`
- `getHeight(): int`
- `getAspectRatio(): float`
- `getExtension(): string`
- `getMimeType(): string`
- `isAnimated(): bool`
- `getDriver(): DriverInterface`

#### Configuration

- `upscale(bool $enabled = false): self` — allow/disallow upscaling in resize operations
- `isUpscale(): bool`
- `useGifsicle(bool $enabled = true): self` — use Gifsicle as an extra optimization pass for GIF output (if installed)
- `isAvailableGifsicle(): bool`
- `setGifsiclePath(string $path): self`
- `setGifsicleLossy(int $value): self`
- `getGifsicleLossy(): int`

#### Transformations

- `resize(int $width, ?int $height = null, bool $preserveAspectRatio = true, bool $upscale = false): self`
- `resizeToWidth(int $width): self`
- `resizeToHeight(int $height): self`
- `resizeToFit(int $maxWidth, int $maxHeight, bool $upscale = false): self`
- `resizeToFill(int $width, int $height, bool $upscale = false): self`
- `resizeCanvas(int $width, ?int $height = null, string $position = 'center'): self`
- `scale(float $ratio, bool $upscale = false): self`
- `crop(int $x, int $y, int $width, int $height): self`
- `fit(int $width, int $height, bool $upscale = false): self`
- `rotate(float $angle, string $backgroundColor = 'transparent'): self`
- `flip(string $mode = 'horizontal'): self`
- `flipHorizontal(): self`
- `flipVertical(): self`

#### Filters & Effects

- `blur(int $amount = 1): self`
- `sharpen(int $amount = 1): self`
- `brightness(int $level): self`
- `contrast(int $level): self`
- `gamma(float $correction): self`
- `colorize(int $red, int $green, int $blue): self`
- `greyscale(): self`
- `sepia(): self`
- `pixelate(int $size): self`
- `invert(): self`
- `watermark($watermark, string $position = 'bottom-right', int $offsetX = 10, int $offsetY = 10): self`

#### Cleanup

- `stripExif(): self` — remove EXIF metadata from the image

## License

MIT License. See LICENSE file for details.
