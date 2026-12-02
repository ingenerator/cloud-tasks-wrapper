<?php

declare(strict_types=1);

namespace test\unit\Ingenerator\CloudTasksWrapper\Client;

use DateInterval;
use DateTimeImmutable;
use Google\Cloud\Tasks\V2\HttpRequest;
use Google\Cloud\Tasks\V2\Task;
use Google\Protobuf\Timestamp;
use Ingenerator\CloudTasksWrapper\Client\CreateTaskOptions;
use Ingenerator\CloudTasksWrapper\Client\TaskFactory;
use Ingenerator\CloudTasksWrapper\TaskTypeConfig;
use Ingenerator\CloudTasksWrapper\TestHelpers\TaskTypeConfigStub;
use Ingenerator\PHPUtils\DateTime\DateTimeImmutableFactory;
use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function iterator_to_array;

/**
 * @phpstan-import-type TPartialCreateTaskOptions from CreateTaskOptions
 * @phpstan-import-type TQueueConfigArray from TaskTypeConfig
 */
final class TaskFactoryTest extends TestCase
{
    private const array QUEUE_DEV_EUROPE_MY_QUEUE = [
        'project' => 'dev',
        'location' => 'europe',
        'name' => 'my-queue',
    ];

    /**
     * @return Iterator<string, array{TPartialCreateTaskOptions, array<string, string>, string}>
     */
    public static function provider_body_encoding(): Iterator
    {
        yield 'form body' => [
            ['body' => ['form' => ['foo' => 'bar', 'child' => ['any' => 'thing']]]],
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'foo=bar&child%5Bany%5D=thing',
        ];

        yield 'json body' => [
            ['body' => ['json' => ['foo' => 'bar', 'child' => ['any' => 'thing']]]],
            ['Content-Type' => 'application/json'],
            '{"foo":"bar","child":{"any":"thing"}}',
        ];

        yield 'form body with custom header' => [
            [
                'body' => ['form' => ['foo' => 'bar']],
                'headers' => ['X-foo' => 'bar'],
            ],
            ['X-foo' => 'bar', 'Content-Type' => 'application/x-www-form-urlencoded'],
            'foo=bar',
        ];

        yield 'form body with custom content type' => [
            [
                'body' => ['form' => ['foo' => 'bar']],
                'headers' => ['Content-Type' => 'text/plain'],
            ],
            ['Content-Type' => 'text/plain'],
            'foo=bar',
        ];

        yield 'string body' => [
            ['body' => 'My custom payload'],
            [],
            'My custom payload',
        ];

        yield 'empty body' => [
            [],
            [],
            '',
        ];
    }

    /**
     * @param TPartialCreateTaskOptions $opts
     * @param array<string, string> $expect_headers
     */
    #[DataProvider('provider_body_encoding')]
    public function testItEncodesBodyAndSetsDefaultContentTypeHeaderOnTheTask(
        array $opts,
        array $expect_headers,
        string $expect_body,
    ): void {
        $task = $this->newSubject()
            ->createTask($this->taskTypeConfig(), new CreateTaskOptions(...$opts));

        $request = $task->getHttpRequest();
        $this->assertInstanceOf(HttpRequest::class, $request);

        ksort($expect_headers);
        $actual_headers = iterator_to_array($request->getHeaders());
        ksort($actual_headers);

        $this->assertSame(
            ['headers' => $expect_headers, 'body' => $expect_body],
            ['headers' => $actual_headers, 'body' => $request->getBody()],
        );
    }

    /**
     * @param TPartialCreateTaskOptions $opts
     */
    #[TestWith([[], ''])]
    #[TestWith([['task_id' => 'absad237'], 'projects/dev/locations/europe/queues/my-queue/tasks/absad237'])]
    #[TestWith([['task_id_from' => 'some application string'], 'projects/dev/locations/europe/queues/my-queue/tasks/4b8c4feeb019bce54dc03b087553ae8d5066115ccf5221a1dca26a8fdec9c50e'])]
    #[TestWith([['task_id_hash_options' => true, 'query' => ['foo' => 'bar']], 'projects/dev/locations/europe/queues/my-queue/tasks/3df72e8aa366b11673ef39afe363cd090d6b60b55b274b236752b6decad590be'])]
    #[TestWith([['task_id_from' => 'app-type', 'task_id_hash_options' => true], 'projects/dev/locations/europe/queues/my-queue/tasks/a81b205ac8b60d502d0c32271be3c131380384a10700f7b469f84d8e6bdf3f8e'])]
    #[TestWith([['task_id_from' => 'app-type', 'task_id_hash_options' => true, 'query' => ['foo' => 'bar']], 'projects/dev/locations/europe/queues/my-queue/tasks/59c9944a18e175c30831ce9b7ded47bc48aba09f8b0e920f21c44d7e72b6b2fe'])]
    #[TestWith([['task_id_from' => 'app-type', 'task_id_hash_options' => true, 'headers' => ['X-foo' => 'bar']], 'projects/dev/locations/europe/queues/my-queue/tasks/8dbbc54179cb185b6ff25c4765403adea4692aa35f69594af1ab3b254e3dcd15'])]
    #[TestWith([['task_id_from' => 'app-type', 'task_id_hash_options' => true, 'schedule_send_after' => '2020-09-04 00:00:00 +01:00'], 'projects/dev/locations/europe/queues/my-queue/tasks/90372598891aabbb05ea2461ff3164aba8fd7e9de42d9c9f5418309cb9a015dc'])]
    public function testItBuildsTaskNameFromExplicitIdOrHashableValue(array $opts, string $expect): void
    {
        if (isset($opts['schedule_send_after'])) {
            $this->assertIsString($opts['schedule_send_after']);
            $opts['schedule_send_after'] = new DateTimeImmutable($opts['schedule_send_after']);
        }

        $task = $this
            ->newSubject()
            ->createTask(
                $this->taskTypeConfig(queue: self::QUEUE_DEV_EUROPE_MY_QUEUE),
                new CreateTaskOptions(...$opts),
            );

        $this->assertSame($expect, $task->getName());
    }

    #[TestWith(['2020-12-07 11:03:02.3082', 60, '2020-12-07T11:06:00.0000', 'app-task-id@1607339160.000000'])]
    #[TestWith(['2020-12-07 11:04:59.9999', 60, '2020-12-07T11:06:00.0000', 'app-task-id@1607339160.000000'])]
    #[TestWith(['2020-12-07 11:05:00.0001', 60, '2020-12-07T11:11:00.0000', 'app-task-id@1607339460.000000'])]
    #[TestWith(['2020-12-07 11:05:00.0001', 30, '2020-12-07T11:10:30.0000', 'app-task-id@1607339430.000000'])]
    public function testItSchedulesThrottledTasksAtTheEndOfTheWindow(
        string $create_at,
        int $delay_secs,
        string $expect_at,
        string $expect_id_from,
    ): void {
        $task = $this->newSubject()->createTask(
            $this->taskTypeConfig(queue: self::QUEUE_DEV_EUROPE_MY_QUEUE),
            new CreateTaskOptions(
                throttle_interval: new DateInterval('PT5M'),
                throttle_delay_secs: $delay_secs,
                task_id_from: 'app-task-id',
                _create_time: new DateTimeImmutable($create_at),
            ),
        );

        $expected_at = new DateTimeImmutable($expect_at);
        $this->assertHasScheduleTime($expected_at, $task);
        $this->assertSame(
            'projects/dev/locations/europe/queues/my-queue/tasks/'.hash('sha256', $expect_id_from),
            $task->getName(),
        );
    }

    public function testItUsesCurrentTimeWhenThrottlingWithoutExplicitCreateTime(): void
    {
        $created_at = new DateTimeImmutable();
        $options = new CreateTaskOptions(
            throttle_interval: new DateInterval('PT1H'),
            throttle_delay_secs: 60,
            task_id_from: 'anything',
        );
        $task = $this->newSubject()->createTask($this->taskTypeConfig(), $options);

        $this->assertTrue($task->hasScheduleTime(), 'Task should have a schedule time');
        $schedule_time = $task->getScheduleTime();
        $this->assertInstanceOf(Timestamp::class, $schedule_time);
        $scheduled_at = DateTimeImmutableFactory::atMicrotime(
            ((int) $schedule_time->getSeconds()) + ($schedule_time->getNanos() / 1_000_000_000),
        );
        // If real time is right at the end of bucketing window, the event will fire as little as 60 seconds in the future
        $this->assertGreaterThan($created_at->modify('+59 seconds'), $scheduled_at);
    }

    public function testItPreservesFractionalScheduleTime(): void
    {
        $expected_at = new DateTimeImmutable('2020-12-07 11:03:02.3082');
        $task = $this->newSubject()->createTask(
            $this->taskTypeConfig(),
            new CreateTaskOptions(schedule_send_after: $expected_at),
        );

        $this->assertHasScheduleTime($expected_at, $task);
    }

    private function assertHasScheduleTime(DateTimeImmutable $expected_at, Task $task): void
    {
        $this->assertTrue($task->hasScheduleTime());
        $schedule_time = $task->getScheduleTime();
        $this->assertInstanceOf(Timestamp::class, $schedule_time);

        $this->assertSame(
            [
                'seconds' => $expected_at->getTimestamp(),
                'nanos' => (int) $expected_at->format('u') * 1000,
            ],
            [
                'seconds' => $schedule_time->getSeconds(),
                'nanos' => $schedule_time->getNanos(),
            ],
        );
    }

    /**
     * @param TQueueConfigArray $queue
     */
    private function taskTypeConfig(array $queue = ['project' => 'my', 'location' => 'us', 'name' => 'other']): TaskTypeConfig
    {
        return TaskTypeConfigStub::withTaskType(
            'test-task',
            ['queue' => $queue],
        )->getConfig('test-task');
    }

    private function newSubject(): TaskFactory
    {
        return new TaskFactory();
    }
}
