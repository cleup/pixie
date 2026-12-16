<?php

namespace Cleup\Pixie\Exceptions;

class InvalidConfigException extends \Exception
{
    /**
     * Create exception for an invalid driver name
     *
     * @param string $driver Driver name
     * @return self
     */
    public static function invalidDriver(string $driver): self
    {
        return new self("Invalid image driver: {$driver}");
    }

    /**
     * Create exception for an unusable gifsicle executable
     *
     * @param string $path Executable path
     * @return self
     */
    public static function gifsicleNotFound(string $path): self
    {
        return new self("GIFsicle executable not found or not runnable: {$path}");
    }
}
