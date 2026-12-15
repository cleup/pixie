<?php

namespace Cleup\Pixie\Exceptions;

class ImageException extends \Exception
{
        /**
     * Create exception for empty or missing image input
     *
     * @return self
     */
public static function invalidInput(): self
    {
        return new self("Image path must be provided and cannot be empty");
    }

        /**
     * Create exception for a missing image file
     *
     * @param string $path File path
     * @return self
     */
public static function fileNotFound(string $path): self
    {
        return new self("Image file not found: {$path}");
    }

        /**
     * Create exception for an unreadable or invalid image
     *
     * @param string $path File path
     * @return self
     */
public static function invalidImage(string $path): self
    {
        return new self("Invalid image file: {$path}");
    }

        /**
     * Create exception for an unsupported image format
     *
     * @param string $format Format name or MIME type
     * @return self
     */
public static function unsupportedFormat(string $format): self
    {
        return new self("Unsupported image format: {$format}");
    }

        /**
     * Create exception for a failed image operation
     *
     * @param string $operation Operation name
     * @param \Throwable|null $previous Original exception
     * @return self
     */
public static function operationFailed(
        string $operation,
        ?\Throwable $previous = null
    ): self {
        return new self(
            "Image operation failed: {$operation}",
            0,
            $previous
        );
    }

        /**
     * Create exception when animation preservation fails
     *
     * @return self
     */
public static function animationPreservationFailed(): self
    {
        return new self("Failed to preserve animation");
    }

        /**
     * Create exception for a missing or unwritable directory
     *
     * @param string $path Directory path
     * @return self
     */
public static function directoryNotFound(string $path): self
    {
        return new self("The directory was not found or is not writable: {$path}");
    }
}
