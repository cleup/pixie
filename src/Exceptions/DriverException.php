<?php

namespace Cleup\Pixie\Exceptions;

class DriverException extends \Exception
{
    /**
     * Create exception for an unavailable driver
     *
     * @param string $driver Driver name
     * @return self
     */
    public static function notAvailable(string $driver): self
    {
        return new self("Image driver not available: {$driver}");
    }

    /**
     * Create exception for an unsupported driver method
     *
     * @param string $method Method name
     * @return self
     */
    public static function methodNotSupported(string $method): self
    {
        return new self("Method not supported by current driver: {$method}");
    }
}
