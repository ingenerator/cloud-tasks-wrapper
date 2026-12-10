<?php

declare(strict_types=1);

namespace test\unit\Ingenerator\CloudTasksWrapper\Client;

use DateInterval;
use DateTimeImmutable;
use Ingenerator\CloudTasksWrapper\Client\CreateTaskOptions;
use InvalidArgumentException;
use Iterator;
use LogicException;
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
            // Can't specify a json body that is not an array
            ['body' => ['json' => 'not-an-array']],
            'json body must be an array',
        ];
        yield [
            // Can't specify a form body that is not an array
            ['body' => ['form' => 'not-an-array']],
            'form body must be an array',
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
        $this->assertSame($expectQuery, $subject->query);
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
     * @return Iterator<string, array{TPartialCreateTaskOptions, array<string, string>, string|null, bool}>
     */
    public static function provider_body_encoding(): Iterator
    {
        yield 'form body' => [
            ['body' => ['form' => ['foo' => 'bar', 'child' => ['any' => 'thing']]]],
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'foo=bar&child%5Bany%5D=thing',
            true,
        ];

        yield 'json body' => [
            ['body' => ['json' => ['foo' => 'bar', 'child' => ['any' => 'thing']]]],
            ['Content-Type' => 'application/json'],
            '{"foo":"bar","child":{"any":"thing"}}',
            true,
        ];

        yield 'form body with custom header' => [
            [
                'body' => ['form' => ['foo' => 'bar']],
                'headers' => ['X-foo' => 'bar'],
            ],
            ['Content-Type' => 'application/x-www-form-urlencoded', 'X-foo' => 'bar'],
            'foo=bar',
            true,
        ];

        yield 'form body with custom content type' => [
            [
                'body' => ['form' => ['foo' => 'bar']],
                'headers' => ['Content-Type' => 'text/plain'],
            ],
            ['Content-Type' => 'text/plain'],
            'foo=bar',
            true,
        ];

        yield 'string body' => [
            ['body' => 'My custom payload'],
            [],
            'My custom payload',
            false,
        ];

        yield 'null body' => [
            ['body' => null],
            [],
            null,
            false,
        ];
    }

    /**
     * @param TPartialCreateTaskOptions $options
     * @param array<string, string> $expected_headers
     */
    #[DataProvider('provider_body_encoding')]
    public function testWithBodyEncodedEncodesStructuredBodiesWithoutMutatingOriginal(
        array $options,
        array $expected_headers,
        ?string $expected_body,
        bool $expect_new_instance,
    ): void {
        $options['query'] = ['preserved' => 'value'];
        $subject = new CreateTaskOptions(...$options);

        $encoded = $subject->withBodyEncoded();

        $this->assertSame(
            $expect_new_instance,
            $subject !== $encoded,
            'Expect new instance (or not)',
        );
        $this->assertSame(
            [
                'query' => ['preserved' => 'value'],
                'headers' => $expected_headers,
                'body' => $expected_body,
            ],
            [
                'query' => $encoded->query,
                'headers' => $encoded->headers,
                'body' => $encoded->body,
            ],
        );
    }

    /**
     * @return Iterator<string, array{TPartialCreateTaskOptions, string|null, bool}>
     */
    public static function provider_task_id_calculation(): Iterator
    {
        yield 'task ID from source string' => [
            ['task_id_from' => 'some application string'],
            '4b8c4feeb019bce54dc03b087553ae8d5066115ccf5221a1dca26a8fdec9c50e',
            true,
        ];

        yield 'task ID from hash options without source string' => [
            ['task_id_hash_options' => true, 'query' => ['foo' => 'bar']],
            '3df72e8aa366b11673ef39afe363cd090d6b60b55b274b236752b6decad590be',
            true,
        ];

        yield 'task ID from source and hash options' => [
            ['task_id_from' => 'app-type', 'task_id_hash_options' => true],
            'a81b205ac8b60d502d0c32271be3c131380384a10700f7b469f84d8e6bdf3f8e',
            true,
        ];

        yield 'task ID from source, query and hash options' => [
            ['task_id_from' => 'app-type', 'task_id_hash_options' => true, 'query' => ['foo' => 'bar']],
            '59c9944a18e175c30831ce9b7ded47bc48aba09f8b0e920f21c44d7e72b6b2fe',
            true,
        ];

        yield 'task ID from source, headers and hash options' => [
            ['task_id_from' => 'app-type', 'task_id_hash_options' => true, 'headers' => ['X-foo' => 'bar']],
            '8dbbc54179cb185b6ff25c4765403adea4692aa35f69594af1ab3b254e3dcd15',
            true,
        ];

        yield 'task ID from source, schedule and hash options' => [
            [
                'task_id_from' => 'app-type',
                'task_id_hash_options' => true,
                'schedule_send_after' => new DateTimeImmutable('2020-09-04 00:00:00 +01:00'),
            ],
            '90372598891aabbb05ea2461ff3164aba8fd7e9de42d9c9f5418309cb9a015dc',
            true,
        ];

        yield 'no source or options to hash' => [
            ['task_id_hash_options' => true],
            null,
            false,
        ];

        yield 'empty source string' => [
            ['task_id_from' => ''],
            null,
            false,
        ];

        yield 'zero source string' => [
            ['task_id_from' => '0'],
            '5feceb66ffc86f38d952786c6d696c79c2dbc239dd4e91b46729d73a27fb57e9',
            true,
        ];
    }

    /**
     * @return iterable<string, array{TPartialCreateTaskOptions, string}>
     */
    public static function providerInvalidStateForCalculateId(): iterable
    {
        yield 'body has not been encoded' => [
            ['body' => ['json' => ['foo' => 'bar']]],
            'call withBodyEncoded() first',
        ];

        yield 'throttling not scheduled' => [
            [
                'throttle_interval' => new DateInterval('PT5M'),
                'task_id_from' => 'foo',
            ],
            'call withThrottlingScheduled() first',
        ];
    }

    /**
     * @param TPartialCreateTaskOptions $options
     */
    #[DataProvider('providerInvalidStateForCalculateId')]
    public function testWithTaskIdCalculatedIfOptionsNotPrepared(array $options, string $expectMsg): void
    {
        $subject = new CreateTaskOptions(...$options);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains($expectMsg);

        $subject->withTaskIdCalculated();
    }

    public function testWithTaskIdWorksAfterAllOptionsPrepared(): void
    {
        $subject = new CreateTaskOptions(
            throttle_interval: new DateInterval('PT5M'),
            body: ['json' => ['foo' => 'bar']],
            task_id_from: 'app-task-id',
            task_id_hash_options: true,
        );

        $calculated = $subject
            ->withBodyEncoded()
            ->withThrottlingScheduled(new DateTimeImmutable('2020-12-07 11:03:02'))
            ->withTaskIdCalculated();

        $this->assertNotNull($calculated->task_id);
    }

    /**
     * @param TPartialCreateTaskOptions $options
     */
    #[DataProvider('provider_task_id_calculation')]
    public function testWithTaskIdCalculatedPreservesOptionsAndDoesNotMutateOriginal(
        array $options,
        ?string $expected_task_id,
        bool $expect_new_instance,
    ): void {
        $subject = new CreateTaskOptions(...$options);

        $calculated = $subject->withTaskIdCalculated();

        $this->assertSame($expect_new_instance, $subject !== $calculated);
        $this->assertSame(
            [
                'task_id' => $expected_task_id,
                'task_id_from' => $expect_new_instance ? null : $subject->task_id_from,
                'task_id_hash_options' => $expect_new_instance ? false : $subject->task_id_hash_options,
                'query' => $options['query'] ?? [],
                'headers' => $options['headers'] ?? [],
                'schedule_send_after' => $options['schedule_send_after'] ?? null,
            ],
            [
                'task_id' => $calculated->task_id,
                'task_id_from' => $calculated->task_id_from,
                'task_id_hash_options' => $calculated->task_id_hash_options,
                'query' => $calculated->query,
                'headers' => $calculated->headers,
                'schedule_send_after' => $calculated->schedule_send_after,
            ],
        );
    }

    /**
     * @param TPartialCreateTaskOptions $options
     */
    #[TestWith([[], false])]
    #[TestWith([['task_id' => 'explicit-id'], false])]
    #[TestWith([['task_id_from' => 'app-id'], true])]
    #[TestWith([['task_id_from' => ''], true])]
    #[TestWith([['task_id_hash_options' => true], true])]
    public function testShouldCalculateTaskId(
        array $options,
        bool $expected,
    ): void {
        $this->assertSame($expected, new CreateTaskOptions(...$options)->shouldCalculateTaskId());
    }

    /**
     * @param TPartialCreateTaskOptions $options
     */
    #[DataProvider('provider_throttle_delay')]
    public function testThrottleDelayDefaultsToSixtySecondsAndPreservesExplicitValues(
        array $options,
        ?int $expected_delay,
    ): void {
        $subject = new CreateTaskOptions(...$options);

        $this->assertSame($expected_delay, $subject->throttle_delay_secs);
    }

    /**
     * @return Iterator<string, array{TPartialCreateTaskOptions, ?int}>
     */
    public static function provider_throttle_delay(): Iterator
    {
        yield 'default delay' => [[], null];

        yield 'zero delay' => [
            [
                'throttle_interval' => new DateInterval('PT1M'),
                'throttle_delay_secs' => 0,
                'task_id_from' => 'task-id',
            ],
            0,
        ];

        yield 'custom delay' => [
            [
                'throttle_interval' => new DateInterval('PT1M'),
                'throttle_delay_secs' => 30,
                'task_id_from' => 'task-id',
            ],
            30,
        ];
    }

    #[TestWith(['2020-12-07 11:03:02.3082', 60, '2020-12-07T11:06:00.0000', 'app-task-id@1607339160.000000'])]
    #[TestWith(['2020-12-07 11:04:59.9999', 60, '2020-12-07T11:06:00.0000', 'app-task-id@1607339160.000000'])]
    #[TestWith(['2020-12-07 11:05:00.0001', 60, '2020-12-07T11:11:00.0000', 'app-task-id@1607339460.000000'])]
    #[TestWith(['2020-12-07 11:05:00.0001', 30, '2020-12-07T11:10:30.0000', 'app-task-id@1607339430.000000'])]
    #[TestWith(['2020-12-07 11:03:02.3082', 0, '2020-12-07 11:05:00', 'app-task-id@1607339100.000000'])]
    #[TestWith(['2020-12-07 11:05:00.0000', 0, '2020-12-07 11:05:00', 'app-task-id@1607339100.000000'])]
    public function testWithThrottlingScheduledPreservesOtherOptionsAndDoesNotMutateOriginal(
        string $create_at,
        int $delay_secs,
        string $expect_at,
        string $expect_id_from,
    ): void {
        $subject = new CreateTaskOptions(
            throttle_interval: new DateInterval('PT5M'),
            throttle_delay_secs: $delay_secs,
            query: ['foo' => 'bar'],
            headers: ['X-example' => 'value'],
            task_id_from: 'app-task-id',
        );

        $scheduled = $subject->withThrottlingScheduled(new DateTimeImmutable($create_at));
        $this->assertNotSame($subject, $scheduled);
        $this->assertSame(
            [
                'schedule_send_after' => new DateTimeImmutable($expect_at)->format('U.u'),
                'task_id_from' => $expect_id_from,
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'query' => ['foo' => 'bar'],
                'headers' => ['X-example' => 'value'],
            ],
            [
                'schedule_send_after' => $scheduled->schedule_send_after?->format('U.u'),
                'task_id_from' => $scheduled->task_id_from,
                'throttle_interval' => $scheduled->throttle_interval,
                'throttle_delay_secs' => $scheduled->throttle_delay_secs,
                'query' => $scheduled->query,
                'headers' => $scheduled->headers,
            ],
        );
    }

    public function testWithThrottlingScheduledReturnsSameInstanceWithoutInterval(): void
    {
        $subject = new CreateTaskOptions(
            schedule_send_after: new DateTimeImmutable('2020-12-07 11:03:02'),
            task_id: 'explicit-id',
        );

        $this->assertSame(
            $subject,
            $subject->withThrottlingScheduled(new DateTimeImmutable('2020-12-07 11:04:00')),
        );
    }

    /**
     * @return Iterator<string, array{TPartialCreateTaskOptions, array<string, string>, TPartialCreateTaskOptions}>
     */
    public static function provider_with_headers_options(): Iterator
    {
        $schedule_send_after = new DateTimeImmutable('2020-12-07 11:03:02.3082');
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
            (array) $with_headers,
            'Should create new object with expected raw options',
        );

        $this->assertSame($subject->throttle_delay_secs, $with_headers->throttle_delay_secs);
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
            $subject->withHeaders(...$args)->headers,
        );
    }

    /**
     * @return Iterator<string, array{TPartialCreateTaskOptions, TPartialCreateTaskOptions, array<string, mixed>}>
     */
    public static function provider_with_options(): Iterator
    {
        $schedule_send_after = new DateTimeImmutable('2020-12-07 11:03:02.3082');
        $throttle_interval = new DateInterval('PT5M');

        yield 'empty overrides preserve every option' => [
            [
                'schedule_send_after' => $schedule_send_after,
                'custom_handler_url' => 'https://example.test/original',
                'query' => ['original' => 'query'],
                'headers' => ['X-Original' => 'value'],
                'body' => ['json' => ['original' => 'body']],
                'task_id' => 'original-id',
                'throw_on_duplicate' => false,
            ],
            [],
            [
                'schedule_send_after' => $schedule_send_after,
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'custom_handler_url' => 'https://example.test/original',
                'query' => ['original' => 'query'],
                'headers' => ['X-Original' => 'value'],
                'body' => ['json' => ['original' => 'body']],
                'task_id' => 'original-id',
                'task_id_from' => null,
                'task_id_hash_options' => false,
                'throw_on_duplicate' => false,
            ],
        ];

        yield 'overrides every option and replaces arrays' => [
            [
                'schedule_send_after' => $schedule_send_after,
                'custom_handler_url' => 'https://example.test/original',
                'query' => ['original' => 'query'],
                'headers' => ['X-Original' => 'value'],
                'body' => ['json' => ['original' => 'body']],
                'task_id' => 'original-id',
            ],
            [
                'schedule_send_after' => null,
                'throttle_interval' => $throttle_interval,
                'throttle_delay_secs' => 0,
                'custom_handler_url' => 'https://example.test/replacement',
                'query' => ['replacement' => 'query'],
                'headers' => ['X-Replacement' => 'value'],
                'body' => ['form' => ['replacement' => 'body']],
                'task_id' => null,
                'task_id_from' => 'replacement-id',
                'task_id_hash_options' => true,
                'throw_on_duplicate' => false,
            ],
            [
                'schedule_send_after' => null,
                'throttle_interval' => $throttle_interval,
                'throttle_delay_secs' => 0,
                'custom_handler_url' => 'https://example.test/replacement',
                'query' => ['replacement' => 'query'],
                'headers' => ['X-Replacement' => 'value'],
                'body' => ['form' => ['replacement' => 'body']],
                'task_id' => null,
                'task_id_from' => 'replacement-id',
                'task_id_hash_options' => true,
                'throw_on_duplicate' => false,
            ],
        ];

        yield 'overrides reset options to null false zero and empty arrays' => [
            [
                'schedule_send_after' => $schedule_send_after,
                'custom_handler_url' => 'https://example.test/original',
                'query' => ['original' => 'query'],
                'headers' => ['X-Original' => 'value'],
                'body' => ['json' => ['original' => 'body']],
                'task_id' => 'original-id',
                'throw_on_duplicate' => true,
            ],
            [
                'schedule_send_after' => null,
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'custom_handler_url' => null,
                'query' => [],
                'headers' => [],
                'body' => null,
                'task_id' => null,
                'task_id_from' => null,
                'task_id_hash_options' => false,
                'throw_on_duplicate' => false,
            ],
            [
                'schedule_send_after' => null,
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'custom_handler_url' => null,
                'query' => [],
                'headers' => [],
                'body' => null,
                'task_id' => null,
                'task_id_from' => null,
                'task_id_hash_options' => false,
                'throw_on_duplicate' => false,
            ],
        ];

        yield 'overrides clear throttling and hash options' => [
            [
                'throttle_interval' => $throttle_interval,
                'throttle_delay_secs' => 30,
                'task_id_from' => 'original-source',
                'task_id_hash_options' => true,
            ],
            [
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'task_id_from' => null,
                'task_id_hash_options' => false,
            ],
            [
                'schedule_send_after' => null,
                'throttle_interval' => null,
                'throttle_delay_secs' => null,
                'custom_handler_url' => null,
                'query' => [],
                'headers' => [],
                'body' => null,
                'task_id' => null,
                'task_id_from' => null,
                'task_id_hash_options' => false,
                'throw_on_duplicate' => true,
            ],
        ];
    }

    /**
     * @param TPartialCreateTaskOptions $original_options
     * @param TPartialCreateTaskOptions $extra_options
     * @param array<string, mixed> $expected_options
     */
    #[DataProvider('provider_with_options')]
    public function testWithOptionsClonesAndOverridesAllOptions(
        array $original_options,
        array $extra_options,
        array $expected_options,
    ): void {
        $subject = new CreateTaskOptions(...$original_options);

        $with_options = $subject->withOptions($extra_options);

        $this->assertNotSame($subject, $with_options, 'Should return new object instance');
        $this->assertSame($expected_options, (array) $with_options);
    }

    /**
     * @return Iterator<string, array{TPartialCreateTaskOptions, TPartialCreateTaskOptions, string}>
     */
    public static function provider_with_options_invalid_combinations(): Iterator
    {
        $throttle_interval = new DateInterval('PT5M');
        $schedule_send_after = new DateTimeImmutable('2020-12-07 11:03:02.3082');

        yield 'original task ID conflicts with added source ID' => [
            ['task_id' => 'original-id'],
            ['task_id_from' => 'source-id'],
            'task_id',
        ];

        yield 'original source ID conflicts with added task ID' => [
            ['task_id_from' => 'original-source'],
            ['task_id' => 'task-id'],
            'task_id',
        ];

        yield 'original task ID conflicts with added hash options' => [
            ['task_id' => 'original-id'],
            ['task_id_hash_options' => true],
            'task_id',
        ];

        yield 'original custom URL conflicts with added query' => [
            ['custom_handler_url' => 'https://example.test/handler?existing=value'],
            ['query' => ['new' => 'value']],
            'querystring',
        ];

        yield 'original schedule conflicts with added throttling' => [
            ['schedule_send_after' => $schedule_send_after],
            ['throttle_interval' => $throttle_interval, 'task_id_from' => 'source-id'],
            'throttle_interval',
        ];

        yield 'original throttling conflicts with added schedule' => [
            ['throttle_interval' => $throttle_interval, 'task_id_from' => 'source-id'],
            ['schedule_send_after' => $schedule_send_after],
            'schedule_send_after',
        ];

        yield 'added throttling requires a source ID' => [
            [],
            ['throttle_interval' => $throttle_interval],
            'task_id_from',
        ];
    }

    /**
     * @param TPartialCreateTaskOptions $original_options
     * @param TPartialCreateTaskOptions $extra_options
     */
    #[DataProvider('provider_with_options_invalid_combinations')]
    public function testWithOptionsValidatesCombinedOptions(
        array $original_options,
        array $extra_options,
        string $expected_message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($expected_message);

        $subject = new CreateTaskOptions(...$original_options);
        $subject->withOptions($extra_options);
    }
}
