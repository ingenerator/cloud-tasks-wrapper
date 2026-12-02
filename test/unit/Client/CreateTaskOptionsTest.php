<?php

declare(strict_types=1);

namespace test\unit\Ingenerator\CloudTasksWrapper\Client;

use DateInterval;
use DateTimeImmutable;
use Ingenerator\CloudTasksWrapper\Client\CreateTaskOptions;
use Ingenerator\PHPUtils\Object\ObjectPropertyRipper;
use InvalidArgumentException;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-import-type TPartialCreateTaskOptions from CreateTaskOptions
 */
final class CreateTaskOptionsTest extends TestCase
{
    public function testItIsInitialisable(): void
    {
        $this->assertInstanceOf(CreateTaskOptions::class, new CreateTaskOptions(...[]));
    }

    /**
     * @return Iterator<int, array{array<string,mixed>, string}>
     */
    public static function provider_invalid_args(): Iterator
    {
        yield [
            ['body' => ['unexpected']],
            'body',
        ];
        yield [
            // Can't specify both `form` and `json` body types
            ['body' => ['form' => ['foo' => 'bar'], 'json' => ['any' => 'json']]],
            'body',
        ];
        yield [
            // Can't specify `task_id` and `task_id_from`
            ['task_id' => 'something', 'task_id_from' => 'something-else'],
            'task_id',
        ];
        yield [
            // Can't specify `task_id` and `task_id_hash_options`
            ['task_id' => 'something', 'task_id_hash_options' => true],
            'task_id',
        ];
        yield [
            // Can't specify explicit task_id with throttle_interval
            ['task_id' => 'anything', 'throttle_interval' => new DateInterval('PT5M')],
            'throttle_interval',
        ];
        yield [
            // Can't specify schedule_send_after with throttle_interval
            ['schedule_send_after' => new DateTimeImmutable(), 'throttle_interval' => new DateInterval('PT5M')],
            'throttle_interval',
        ];
        yield [
            // Can't specify throttle_interval without task_id_from
            ['throttle_interval' => new DateInterval('PT5M')],
            'task_id_from',
        ];
        yield [
            // Can't specify throttle_delay_secs without throttle_interval
            ['throttle_delay_secs' => 30],
            'throttle_delay_secs',
        ];
    }

    /**
     * @param array<string,mixed> $args
     */
    #[DataProvider('provider_invalid_args')]
    public function testItThrowsOnConstructionWithInvalidArgs(array $args, string $expect_msg): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($expect_msg);
        /* @phpstan-ignore argument.type (deliberately testing invalid args) */
        new CreateTaskOptions(...$args);
    }

    /**
     * @param TPartialCreateTaskOptions $opts
     * @param array<mixed> $expectQuery
     */
    #[TestWith([['query' => ['foo' => 'bar']], true, ['foo' => 'bar']])]
    #[TestWith([['query' => []], false, []])]
    #[TestWith([[], false, []])]
    public function testItCanHaveQuery(array $opts, bool $expectHas, array $expectQuery): void
    {
        $subject = new CreateTaskOptions(...$opts);
        $this->assertSame($expectHas, $subject->hasQuery());
        $this->assertSame($expectQuery, $subject->getQuery());
    }

    /**
     * @param TPartialCreateTaskOptions $opts
     */
    #[TestWith([['query' => ['foo' => 'bar'], 'custom_handler_url' => 'http://some.service/wherever'], true])]
    #[TestWith([['custom_handler_url' => 'http://some.service/wherever?hardcoded=query'], true])]
    #[TestWith([['query' => ['foo' => 'bar'], 'custom_handler_url' => 'http://some.service/wherever?hardcoded=query'], false])]
    public function testItOnlyAllowsQueryWithCustomUrlIfUrlDoesNotContainAQuery(array $opts, bool $is_valid): void
    {
        $e = null;
        try {
            $subject = new CreateTaskOptions(...$opts);
        } catch (InvalidArgumentException $e) {
        }

        if ($is_valid) {
            $this->assertNull($e, (string) $e);
        } else {
            $this->assertInstanceOf(InvalidArgumentException::class, $e);
            $this->assertStringContainsString('querystring', $e->getMessage());
        }
    }

    /**
     * @return Iterator<int, array{TPartialCreateTaskOptions, array<string, string>, string|null}>
     */
    public static function provider_body_encoding(): Iterator
    {
        yield [
            ['body' => ['form' => ['foo' => 'bar', 'child' => ['any' => 'thing']]]],
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'foo=bar&child%5Bany%5D=thing',
        ];
        yield [
            ['body' => ['json' => ['foo' => 'bar', 'child' => ['any' => 'thing']]]],
            ['Content-Type' => 'application/json'],
            '{"foo":"bar","child":{"any":"thing"}}',
        ];
        yield [
            // Merges content-type header with options
            [
                'body' => ['form' => ['foo' => 'bar']],
                'headers' => ['X-foo' => 'bar'],
            ],
            ['X-foo' => 'bar', 'Content-Type' => 'application/x-www-form-urlencoded'],
            'foo=bar',
        ];
        yield [
            // Custom content-type overrides default
            [
                'body' => ['form' => ['foo' => 'bar']],
                'headers' => ['Content-Type' => 'text/plain'],
            ],
            ['Content-Type' => 'text/plain'],
            'foo=bar',
        ];
        yield [
            ['body' => 'My custom payload'],
            [],
            'My custom payload',
        ];
        yield [
            [],
            [],
            null,
        ];
    }

    /**
     * @param TPartialCreateTaskOptions $opts
     * @param array<string, string> $expect_headers
     */
    #[DataProvider('provider_body_encoding')]
    public function testItCanEncodeBodyTypesAndSetsDefaultContentTypeHeader(
        array $opts,
        array $expect_headers,
        ?string $expect_raw_body,
    ): void {
        $subject = new CreateTaskOptions(...$opts);
        $this->assertSame($expect_headers, $subject->getHeaders());
        $this->assertSame($expect_raw_body, $subject->getBodyContent());
    }

    /**
     * @return Iterator<string, array{TPartialCreateTaskOptions, array<string, string>, TPartialCreateTaskOptions}>
     */
    public static function provider_with_headers_options(): Iterator
    {
        $schedule_send_after = new DateTimeImmutable('2020-12-07 11:03:02.3082');
        $create_time = new DateTimeImmutable('2020-12-07 11:02:00');
        $throttle_interval = new DateInterval('PT5M');

        yield 'all defaults' => [
            [],
            ['X-added' => 'yes'],
            [
                'schedule_send_after' => null,
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'custom_handler_url' => null,
                'query' => [],
                'headers' => ['X-added' => 'yes'],
                'body' => null,
                'task_id' => null,
                'task_id_from' => null,
                'task_id_hash_options' => false,
                'throw_on_duplicate' => true,
            ],
        ];

        yield 'all options specified with explicit task ID and schedule time' => [
            [
                'schedule_send_after' => $schedule_send_after,
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'custom_handler_url' => 'https://example.test/task-handler',
                'query' => ['foo' => 'bar'],
                'headers' => ['X-existing' => 'old', 'X-retained' => 'same'],
                'body' => ['json' => ['payload' => 'value']],
                'task_id' => 'explicit-id',
                'task_id_from' => null,
                'task_id_hash_options' => false,
                'throw_on_duplicate' => false,
                '_create_time' => $create_time,
            ],
            ['X-existing' => 'new', 'X-added' => 'yes'],
            [
                'schedule_send_after' => $schedule_send_after,
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'custom_handler_url' => 'https://example.test/task-handler',
                'query' => ['foo' => 'bar'],
                'headers' => ['X-existing' => 'new', 'X-retained' => 'same', 'X-added' => 'yes'],
                'body' => ['json' => ['payload' => 'value']],
                'task_id' => 'explicit-id',
                'task_id_from' => null,
                'task_id_hash_options' => false,
                'throw_on_duplicate' => false,
            ],
        ];

        yield 'all options specified with throttling and hashed task ID' => [
            [
                'schedule_send_after' => null,
                'throttle_interval' => $throttle_interval,
                'throttle_delay_secs' => 30,
                'custom_handler_url' => 'https://example.test/task-handler',
                'query' => ['foo' => 'bar'],
                'headers' => ['X-existing' => 'old', 'X-retained' => 'same'],
                'body' => ['form' => ['payload' => 'value']],
                'task_id' => null,
                'task_id_from' => 'app-task-id',
                'task_id_hash_options' => true,
                'throw_on_duplicate' => false,
                '_create_time' => $create_time,
            ],
            ['X-existing' => 'new', 'X-added' => 'yes'],
            [
                'schedule_send_after' => null,
                'throttle_interval' => $throttle_interval,
                'throttle_delay_secs' => 30,
                'custom_handler_url' => 'https://example.test/task-handler',
                'query' => ['foo' => 'bar'],
                'headers' => ['X-existing' => 'new', 'X-retained' => 'same', 'X-added' => 'yes'],
                'body' => ['form' => ['payload' => 'value']],
                'task_id' => null,
                'task_id_from' => 'app-task-id',
                'task_id_hash_options' => true,
                'throw_on_duplicate' => false,
            ],
        ];
    }

    /**
     * @param TPartialCreateTaskOptions $options
     * @param array<string, string> $headers
     * @param TPartialCreateTaskOptions $expected_options
     */
    #[DataProvider('provider_with_headers_options')]
    public function testWithHeadersClonesAllOptionsAndMergesHeaders(
        array $options,
        array $headers,
        array $expected_options,
    ): void {
        $subject = new CreateTaskOptions(...$options);
        $with_headers = $subject->withHeaders($headers);

        $this->assertNotSame($subject, $with_headers, 'Should return new object instance');

        $this->assertSame(
            $expected_options,
            array_diff_key($with_headers->getRawOptions(), ['_create_time' => true]),
            'Should create new object with expected raw options',
        );

        $this->assertSame(
            $subject->getRawOptions()['_create_time'] ?? null,
            $with_headers->getRawOptions()['_create_time'] ?? null,
            'Clone should have same _create_time',
        );
    }

    /**
     * @return Iterator<string, array{array<string, string>, array{headers: array<string, string>, merge: bool}, array<string, string>}>
     */
    public static function provider_with_headers_merge_or_replace(): Iterator
    {
        yield 'merge overwrites an existing value' => [
            ['X-existing' => 'old', 'X-retained' => 'same'],
            ['headers' => ['X-existing' => 'new'], 'merge' => true],
            ['X-existing' => 'new', 'X-retained' => 'same'],
        ];

        yield 'merge overwrites and adds' => [
            ['X-existing' => 'old', 'X-retained' => 'same'],
            ['headers' => ['X-existing' => 'new', 'X-added' => 'yes'], 'merge' => true],
            ['X-existing' => 'new', 'X-retained' => 'same', 'X-added' => 'yes'],
        ];

        yield 'replace overwrites an existing value' => [
            ['X-existing' => 'old', 'X-discarded' => 'value'],
            ['headers' => ['X-existing' => 'new'], 'merge' => false],
            ['X-existing' => 'new'],
        ];

        yield 'replace adds a new value' => [
            ['X-original' => 'value'],
            ['headers' => ['X-replacement' => 'new'], 'merge' => false],
            ['X-replacement' => 'new'],
        ];

        yield 'replace with an empty array' => [
            ['X-original' => 'value'],
            ['headers' => [], 'merge' => false],
            [],
        ];
    }

    /**
     * @param array<string, string> $original_headers
     * @param array{headers: array<string, string>, merge: bool} $args
     * @param array<string, string> $expected_headers
     */
    #[DataProvider('provider_with_headers_merge_or_replace')]
    public function testWithHeadersMergesOrReplacesHeaders(
        array $original_headers,
        array $args,
        array $expected_headers,
    ): void {
        $subject = new CreateTaskOptions(
            headers: $original_headers,
        );

        $this->assertSame(
            $expected_headers,
            $subject->withHeaders(...$args)->getHeaders(),
        );
    }

    public function testWithHeadersPreservesCalculatedThrottledSchedule(): void
    {
        $subject = new CreateTaskOptions(
            throttle_interval: new DateInterval('PT24H'),
            throttle_delay_secs: 30,
            task_id_from: 'app-task-id',
        );

        $with_headers = $subject->withHeaders(['X-trace' => 'present']);

        $this->assertEquals(
            $subject->getScheduleSendAfter(),
            $with_headers->getScheduleSendAfter(),
            'Cloned object should have same schedule',
        );
    }

    public function testWithHeadersChangesTaskIdWhenHashingOptions(): void
    {
        $subject = new CreateTaskOptions(
            query: ['foo' => 'bar'],
            headers: ['X-existing' => 'old'],
            task_id_from: 'app-task-id',
            task_id_hash_options: true,
        );

        $with_headers = $subject->withHeaders(['X-existing' => 'new']);

        $this->assertSameArraySubset(
            [
                'headers' => ['X-existing' => 'new'],
                'task_id_from' => 'app-task-id',
                'task_id_hash_options' => true,
            ],
            $with_headers->getRawOptions(),
            'Should clone with expected raw options'
        );

        $this->assertNotSame(
            $subject->buildTaskName('/some/queue/path'),
            $with_headers->buildTaskName('/some/queue/path'),
            'Should generate different task ID due to different headers'
        );
    }

    /**
     * @param TPartialCreateTaskOptions $opts
     */
    #[TestWith([[], null])]
    #[TestWith([['task_id' => 'absad237'], '/some/queue/path/tasks/absad237'])]
    #[TestWith([['task_id_from' => 'some application string'], '/some/queue/path/tasks/4b8c4feeb019bce54dc03b087553ae8d5066115ccf5221a1dca26a8fdec9c50e'])]
    #[TestWith([['task_id_hash_options' => true, 'query' => ['foo' => 'bar']], '/some/queue/path/tasks/3df72e8aa366b11673ef39afe363cd090d6b60b55b274b236752b6decad590be'])]
    #[TestWith([['task_id_from' => 'app-type', 'task_id_hash_options' => true], '/some/queue/path/tasks/a81b205ac8b60d502d0c32271be3c131380384a10700f7b469f84d8e6bdf3f8e'])]
    #[TestWith([['task_id_from' => 'app-type', 'task_id_hash_options' => true, 'query' => ['foo' => 'bar']], '/some/queue/path/tasks/59c9944a18e175c30831ce9b7ded47bc48aba09f8b0e920f21c44d7e72b6b2fe'])]
    #[TestWith([['task_id_from' => 'app-type', 'task_id_hash_options' => true, 'headers' => ['X-foo' => 'bar']], '/some/queue/path/tasks/8dbbc54179cb185b6ff25c4765403adea4692aa35f69594af1ab3b254e3dcd15'])]
    #[TestWith([['task_id_from' => 'app-type', 'task_id_hash_options' => true, 'schedule_send_after' => '2020-09-04 00:00:00 +01:00'], '/some/queue/path/tasks/90372598891aabbb05ea2461ff3164aba8fd7e9de42d9c9f5418309cb9a015dc'])]
    public function testItCanBuildTaskNameFromExplicitIdOrHashableValue(array $opts, ?string $expect): void
    {
        if (isset($opts['schedule_send_after'])) {
            $this->assertIsString($opts['schedule_send_after']);
            $opts['schedule_send_after'] = new DateTimeImmutable($opts['schedule_send_after']);
        }
        $subject = new CreateTaskOptions(...$opts);
        $this->assertSame($expect, $subject->buildTaskName('/some/queue/path'));
    }

    /**
     * @param TPartialCreateTaskOptions $opts
     */
    #[TestWith([[], true])]
    #[TestWith([['task_id' => 'foo'], true])]
    #[TestWith([['task_id_from' => 'bar'], true])]
    #[TestWith([['task_id' => 'foo', 'throw_on_duplicate' => false], false])]
    public function testItDefaultsToThrowOnDuplicateTaskIdButCanOverride(array $opts, bool $expect): void
    {
        $subject = new CreateTaskOptions(...$opts);
        $this->assertSame($expect, $subject->shouldThrowOnDuplicate());
    }

    #[TestWith(['2020-12-07 11:03:02.3082', 60, '2020-12-07T11:06:00.0000', 'app-task-id@1607339160.000000'])]
    #[TestWith(['2020-12-07 11:04:59.9999', 60, '2020-12-07T11:06:00.0000', 'app-task-id@1607339160.000000'])]
    #[TestWith(['2020-12-07 11:05:00.0001', 60, '2020-12-07T11:11:00.0000', 'app-task-id@1607339460.000000'])]
    #[TestWith(['2020-12-07 11:05:00.0001', 30, '2020-12-07T11:10:30.0000', 'app-task-id@1607339430.000000'])]
    public function testItCanOptionallyCreateTrailingEdgeThrottle(
        string $create_at,
        int $delay_secs,
        string $expect_at,
        string $expect_id_from,
    ): void {
        $subject = new CreateTaskOptions(
            throttle_interval: new DateInterval('PT5M'),
            throttle_delay_secs: $delay_secs,
            task_id_from: 'app-task-id',
            _create_time: new DateTimeImmutable($create_at),
        );

        $this->assertEquals(new DateTimeImmutable($expect_at), $subject->getScheduleSendAfter());
        // Asserting internal state here - only to get a more obvious assertion failure message if the
        // task name doesn't meet expectation (because from the public interface we can only see the
        // SHA of the resultant value). We still assert the hash as the final source of truth.
        $this->assertEquals($expect_id_from, ObjectPropertyRipper::ripOne($subject, 'task_id_from'));
        $this->assertSame(
            'q/tasks/'.hash('sha256', $expect_id_from),
            $subject->buildTaskName('q')
        );
    }

    public function testItUsesDefaultCreateTimeForThrottleIfNotSet(): void
    {
        $subject = new CreateTaskOptions(
            throttle_interval: new DateInterval('PT1H'),
            throttle_delay_secs: 60,
            task_id_from: 'anything',
        );
        $scheduled = $subject->getScheduleSendAfter();
        // Actual value is asserted above, this just tests that the flow didn't require an explicit date
        $this->assertInstanceOf(DateTimeImmutable::class, $scheduled);
        $this->assertSame($scheduled, $subject->getScheduleSendAfter(), 'Scheduled send after is immutable');
        // If real time is right at the end of bucketing window, the event will fire as little as 60 seconds in the future
        $this->assertGreaterThan(new DateTimeImmutable('+59 seconds'), $scheduled);
    }

    /**
     * @param array<string, mixed> $expect
     * @param array<string, mixed> $actual
     */
    private function assertSameArraySubset(array $expect, array $actual, ?string $msg = null): void
    {
        $actual_subset = array_intersect_key($actual, $expect);
        ksort($actual_subset);
        ksort($expect);
        $this->assertSame(
            $expect,
            $actual_subset,
            $msg ?? 'Expected actual array to exactly contain the expected subset',
        );
    }
}
