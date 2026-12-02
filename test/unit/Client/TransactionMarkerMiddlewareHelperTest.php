<?php

declare(strict_types=1);

/**
 * @author    Craig Gosman <craig@ingenerator.com>
 *
 * @licence   proprietary
 */

namespace unit\Client;

use DateTimeImmutable;
use Ingenerator\CloudTasksWrapper\Client\CreateTaskOptions;
use Ingenerator\CloudTasksWrapper\Client\TransactionMarkerMiddlewareHelper;
use Ingenerator\CloudTasksWrapper\Server\Middleware\TransactionMarkerMiddleware;
use Ingenerator\PHPUtils\DateTime\DateTimeImmutableFactory;
use PHPUnit\Framework\TestCase;

use function uniqid;

final class TransactionMarkerMiddlewareHelperTest extends TestCase
{
    private const string CREATE_TIME = '2026-12-02 10:06:02.001001';

    public function testItAddsHeaderOptionsToCreateTask(): void
    {
        $options = new CreateTaskOptions(
            headers: ['X-CustomHeader' => 'foo'],
            // Specify explicit create_time to prove that it is part of the cloned result
            _create_time: new DateTimeImmutable(self::CREATE_TIME),
        );

        $uuid = uniqid();
        $expiry = DateTimeImmutableFactory::atUnixSeconds(1570792394);
        $this->assertEquals(
            new CreateTaskOptions(
                headers: [
                    'X-CustomHeader' => 'foo',
                    TransactionMarkerMiddleware::TRANSACTION_MARKER_HEADER => $uuid,
                    TransactionMarkerMiddleware::TRANSACTION_MARKER_EXPIRE_HEADER => '2019-10-11 11:13:14',
                ],
                _create_time: new DateTimeImmutable(self::CREATE_TIME),
            ),
            TransactionMarkerMiddlewareHelper::addTransactionMarkerHeaders($options, $uuid, $expiry)
        );
    }
}
