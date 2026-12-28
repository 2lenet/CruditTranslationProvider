<?php

declare(strict_types=1);

namespace Lle\CruditTranslationProvider\Provider;

use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Thrown while downloading a response that exceeds the "max_size" option of the DSN.
 */
final class ResponseTooLargeException extends TransportException
{
    public function __construct(float $maxSizeInMegabytes)
    {
        parent::__construct(sprintf(
            'The response is larger than %s MB: raise the "max_size" option of the DSN if it is expected.',
            rtrim(rtrim(number_format($maxSizeInMegabytes, 2, '.', ''), '0'), '.')
        ));
    }
}
