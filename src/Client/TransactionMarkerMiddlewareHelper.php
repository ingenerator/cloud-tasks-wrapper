<?php

declare(strict_types=1);

/**
 * @author    Craig Gosman <craig@ingenerator.com>
 *
 * @licence   BSD-3-Clause
 */

namespace Ingenerator\CloudTasksWrapper\Client;

use DateTimeImmutable;
use Ingenerator\CloudTasksWrapper\Server\Middleware\TransactionMarkerMiddleware;
use Ingenerator\PHPUtils\DateTime\DateString;

class TransactionMarkerMiddlewareHelper
{
    public static function addTransactionMarkerHeaders(CreateTaskOptions $options, string $uuid, DateTimeImmutable $expiry): CreateTaskOptions
    {
        return $options->withHeaders([
            TransactionMarkerMiddleware::TRANSACTION_MARKER_HEADER => $uuid,
            TransactionMarkerMiddleware::TRANSACTION_MARKER_EXPIRE_HEADER => DateString::ymdhis($expiry),
        ]);
    }
}
