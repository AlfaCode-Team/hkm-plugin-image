<?php

declare(strict_types=1);

namespace Plugins\Image\Application\Exceptions;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\HttpStatusAware;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;

/** The stored file exists but is not an image the engine can decode (or is over a configured limit). */
final class UnprocessableSourceException extends ServiceException implements HttpStatusAware
{
    public function httpStatus(): int
    {
        return 422;
    }
}
