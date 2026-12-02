<?php

declare(strict_types=1);

namespace Ingenerator\CloudTasksWrapper\Client;

use DateInterval;
use DateTimeImmutable;
use Google\Cloud\Tasks\V2\HttpMethod;
use Google\Cloud\Tasks\V2\HttpRequest;
use Google\Cloud\Tasks\V2\OidcToken;
use Google\Cloud\Tasks\V2\Task;
use Google\Protobuf\Timestamp;
use Ingenerator\CloudTasksWrapper\TaskTypeConfig;
use Ingenerator\PHPUtils\DateTime\Clock\RealtimeClock;
use Ingenerator\PHPUtils\DateTime\DateTimeImmutableFactory;
use Ingenerator\PHPUtils\StringEncoding\JSON;
use InvalidArgumentException;

use function array_keys;
use function ceil;
use function hash;
use function http_build_query;
use function implode;

/**
 * @internal
 */
final class TaskFactory
{
    public function __construct(
        private readonly RealtimeClock $clock,
    ) {
    }

    public function createTask(TaskTypeConfig $task_type, CreateTaskOptions $options): Task
    {
        [$headers, $body] = $this->encodeBody($options);

        $schedule_send_after = $options->schedule_send_after;
        $task_id_from = $options->task_id_from;
        if ($options->throttle_interval instanceof DateInterval) {
            $schedule_send_after = $this->calculateThrottledScheduleTime($options);
            $task_id_from .= '@'.$schedule_send_after->format('U.u');
        }

        if ($options->task_id_hash_options) {
            $task_id_from = $this->appendOptionsToTaskIdFrom(
                $task_id_from ?? '',
                $schedule_send_after,
                $options->query,
                $headers,
            );
        }

        $task_name = $this->buildTaskName(
            $task_type->getQueuePath(),
            $options->task_id,
            $task_id_from,
        );

        $handler_url = $options->custom_handler_url ?? $task_type->getHandlerUrl();
        if ($options->hasQuery()) {
            $handler_url .= '?'.http_build_query($options->query);
        }

        // Note passing the array values through array_filter first - protobuf internally differentiates
        // between a field that is not present / undefined vs one that is explicitly set to null
        // and some fields don't have valid `null` values
        return new Task(array_filter(
            [
                'name' => $task_name,
                'http_request' => new HttpRequest(array_filter(
                    [
                        'url' => $handler_url,
                        'http_method' => HttpMethod::POST,
                        'oidc_token' => $this->oidcTokenUnlessAnonymous(
                            $task_type->getSignerEmail(),
                            $task_type->getCustomTokenAudience()
                        ),
                        'headers' => $headers,
                        'body' => $body,
                    ]
                )),
                'schedule_time' => $this->toTimestampOrNull($schedule_send_after),
            ]
        ));
    }

    /**
     * @return array{array<string, string>, string|null}
     */
    private function encodeBody(CreateTaskOptions $options): array
    {
        $headers = $options->headers;
        $body = $options->body;
        if (!is_array($body)) {
            return [$headers, $body];
        }

        $has_single_type = count($body) === 1;

        $encoded = match (true) {
            $has_single_type && array_key_exists('json', $body) => [
                'body' => JSON::encode($body['json'], false),
                'Content-Type' => 'application/json',
            ],
            $has_single_type && array_key_exists('form', $body) => [
                'body' => http_build_query($body['form']),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            default => throw new InvalidArgumentException('Invalid body type: '.implode(',', array_keys($body))),
        };

        $headers['Content-Type'] ??= $encoded['Content-Type'];

        return [$headers, $encoded['body']];
    }

    private function calculateThrottledScheduleTime(CreateTaskOptions $options): DateTimeImmutable
    {
        assert($options->throttle_interval instanceof DateInterval, 'Only called if throttling set');

        $now = $this->clock->getDateTime();

        // Round up the current time to the end of the next bucketing window.
        // E.g. a task executed at 11:03:30 with a `PT5M` interval will be rounded up to 11:05:00.
        $bucket_seconds = $this->calculateIntervalSeconds($options->throttle_interval);
        $bucket_ends_ts = (int) ($bucket_seconds * ceil($now->format('U.u') / $bucket_seconds));

        // Then add the throttle delay to get the time the task should actually run.
        // So e.g. with the default 60 second delay, our 11:03:30 task will run at 11:06:00.
        // The delay just needs to be long enough to guarantee that anything that created a task at 11:04:59.999999 will
        // have completed / committed any work-in-progress by the time the deferred task is executed.
        return DateTimeImmutableFactory::atUnixSeconds($bucket_ends_ts + $options->throttle_delay_secs);
    }

    private function calculateIntervalSeconds(DateInterval $interval): int
    {
        $start = new DateTimeImmutable();
        $end = $start->add($interval);

        return $end->getTimestamp() - $start->getTimestamp();
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    private function appendOptionsToTaskIdFrom(
        string $task_id_from,
        ?DateTimeImmutable $schedule_send_after,
        array $query,
        array $headers,
    ): string {
        $parts = [];
        if ($schedule_send_after instanceof DateTimeImmutable) {
            $parts[] = '@'.$schedule_send_after->format('U.u');
        }
        if ($query !== []) {
            $parts[] = '?'.http_build_query($query);
        }
        if ($headers !== []) {
            $parts[] = JSON::encode($headers);
        }

        return $task_id_from.implode('', $parts);
    }

    private function buildTaskName(string $queue_path, ?string $task_id, ?string $task_id_from): ?string
    {
        if ($task_id_from) {
            $id = hash('sha256', $task_id_from);
        } elseif ($task_id) {
            $id = $task_id;
        } else {
            return null;
        }

        return $queue_path.'/tasks/'.$id;
    }

    private function oidcTokenUnlessAnonymous(string $email, ?string $custom_audience): ?OidcToken
    {
        if ($email === 'anonymous') {
            return null;
        }

        $options = [
            'service_account_email' => $email,
        ];
        if ($custom_audience !== null) {
            $options['audience'] = $custom_audience;
        }

        return new OidcToken($options);
    }

    private function toTimestampOrNull(?DateTimeImmutable $datetime): ?Timestamp
    {
        if (!$datetime instanceof DateTimeImmutable) {
            return null;
        }

        return new Timestamp(
            [
                'seconds' => $datetime->getTimestamp(),
                'nanos' => 1000 * $datetime->format('u'),
            ]
        );
    }
}
