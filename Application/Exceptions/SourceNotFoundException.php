<?php

declare(strict_types=1);

namespace Plugins\Image\Application\Exceptions;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\HttpStatusAware;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;

/** The stored image a derivative was asked for does not exist. An ordinary outcome, hence 404 and not a page. */
final class SourceNotFoundException extends ServiceException implements HttpStatusAware
{
    public function httpStatus(): int
    {
        return 404;
    }
}
