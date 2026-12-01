<?php

namespace Ingenerator\CloudTasksWrapper\Client;

use DateInterval;
use DateTimeImmutable;
use Ingenerator\PHPUtils\DateTime\DateTimeImmutableFactory;
use Ingenerator\PHPUtils\StringEncoding\JSON;
use InvalidArgumentException;

use function array_keys;
use function ceil;
use function hash;
use function http_build_query;
use function str_contains;

/**
 * @phpstan-type TBodyArray array{json: mixed}|array{form: array<string, mixed>}
 * @phpstan-type TPartialCreateTaskOptions array{
 *   _create_time?: DateTimeImmutable,
 *   custom_handler_url?: string|null,
 *   throw_on_duplicate?: bool,
 *   throttle_delay_secs?: int|null,
 *   throttle_interval?: DateInterval|null,
 *   query?: array<string, mixed>,
 *   headers?: array<string, string>,
 *   body?: TBodyArray|string|null,
 *   schedule_send_after?: DateTimeImmutable|null,
 *   task_id?: string|null,
 *   task_id_from?: string|null,
 *   task_id_hash_options?: bool,
 * }
 */
final class CreateTaskOptions
{
    /**
     * @var TPartialCreateTaskOptions
     */
    private readonly array $_raw_options;

    private readonly ?string $body;

    /**
     * @var array<string, string>
     */
    private readonly array $headers;

    private readonly int $throttle_delay_secs;

    private readonly ?DateTimeImmutable $schedule_send_after;

    private readonly ?string $task_id_from;

    /**
     * Create an instance.
     *
     * See the class property list for the allowed keys and documentation
     *
     * @param DateTimeImmutable $schedule_send_after Optionally specify when the task should first be executed.
     *                                               Cannot be used with $throttle_interval.
     *                                               Note that this is the earliest time Cloud Tasks will dispatch the task, it
     *                                               may be later if the queue is backlogged.
     * @param ?DateInterval $throttle_interval Optional, defer and throttle task execution to run on the provided interval.
     *                                         Use this where e.g. you want to queue a task on high-frequency changes but dedupe / group the
     *                                         executions together once the data for a given record has settled in some way. See main docs for
     *                                         details on usage.
     * @param ?int $throttle_delay_secs Number of seconds to delay execution after the end of a throttling window.
     *                                  Note this internally defaults to 60 seconds if throttling is requested.
     * @param ?string $custom_handler_url optionally specify a complete URL the task should be sent to, otherwise this will come from the TaskTypeConfig
     * @param array<string,mixed> $query optionally add GET parameters to the handler URL
     * @param array<string, string> $headers Extra headers to send with the HTTP request to the task handler.
     *                                       Content-Type will be added (if not already present) if you pass an array $body
     * @param TBodyArray|string|null $body Data to be sent in the body, can be JSON or form-encoded:
     *                                     - to send JSON, 'body' => ['json' => [//data]]
     *                                     - to send form, 'body' => ['form' => [//data]]
     * @param ?string $task_id Optional, specify a task ID for server-side dedupe by Cloud Tasks.
     *                        Note per the docs this significantly reduces throughput especially if it is not a
     *                        well-distributed hash value. For fastest dispatch allow Cloud Tasks to duplicate
     *                        and deal with de-duping on receipt (necessary anyway as Tasks is always
     *                        at-least-once delivery).
     * @param ?string $task_id_from Optional, *instead* of task_id, specify task_id_from to have the library automatically
     *                              calculate the task_id as an SHA256 hash of the application-provided string. Supports the
     *                              common case where you want to use a known string for deduping, but want the throughput of
     *                              well-distributed random-like task names.
     * @param bool $task_id_hash_options  Optional, combine with `task_id_from` to include header, query values and schedule_send_after in the hashed ID.
     *                                    It's very common you just want to dedupe a particular execution at a particular time. This option hashes the
     *                                    values that usually make the submission unique. Can be used with, or without, the task_id_from option.
     * @param bool $throw_on_duplicate Whether to throw on a duplicate task (ALREADY_EXISTS) error, or to treat this as a safe condition.
     *                                 In many cases if you are setting a task_id (or task_id_from) to support server-side deduplication,
     *                                 then it's expected that you may get an `ALREADY_EXISTS` error when a task is deduplicated. Often
     *                                 this can be silently ignored by your app (if you just care it ran once) - set this flag to FALSE
     *                                 to have the wrapper swallow that error.
     * @param DateTimeImmutable $_create_time time the object was created (mostly to provide consistent / testable time-based behaviour)
     */
    public function __construct(
        // Task scheduling options
        ?DateTimeImmutable $schedule_send_after = null,
        private readonly ?DateInterval $throttle_interval = null,
        ?int $throttle_delay_secs = null,

        // Task HTTP request properties
        private readonly ?string $custom_handler_url = null,
        private readonly array $query = [],
        array $headers = [],
        array|string|null $body = null,

        // Task ID / naming options
        private readonly ?string $task_id = null,
        ?string $task_id_from = null,
        private readonly bool $task_id_hash_options = false,
        private readonly bool $throw_on_duplicate = true,

        // Internal / testing params
        private readonly DateTimeImmutable $_create_time = new DateTimeImmutable(),
    ) {
        $this->_raw_options = get_defined_vars();

        if (is_array($body)) {
            $encoded = $this->encodeBodyOption($body);
            $this->body = $encoded['body'];
            $headers['Content-Type'] ??= $encoded['Content-Type'];
        } else {
            $this->body = $body;
        }

        $this->headers = $headers;

        if ($this->task_id && $task_id_from) {
            throw new InvalidArgumentException('Cannot set both task_id and task_id_from');
        }
        if ($this->task_id && $this->task_id_hash_options) {
            throw new InvalidArgumentException('Cannot set both task_id and task_id_hash_options');
        }

        if (str_contains($this->custom_handler_url ?? '', '?') && $this->query !== []) {
            throw new InvalidArgumentException(
                'Cannot set a query if your custom_handler_url already includes a querystring'
            );
        }

        if (isset($throttle_delay_secs) && !$this->throttle_interval) {
            // Only matters if they set it explicitly so we check $options not the property which has a default
            throw new InvalidArgumentException('Cannot use throttle_delay_secs without throttle_interval');
        }

        $this->throttle_delay_secs = $throttle_delay_secs ?? 60;

        if ($this->throttle_interval instanceof DateInterval) {
            if ($schedule_send_after instanceof DateTimeImmutable) {
                throw new InvalidArgumentException('Cannot set both schedule_send_after and throttle_interval');
            }
            if (!$task_id_from) {
                throw new InvalidArgumentException('Cannot set throttle_interval without task_id_from');
            }

            $this->schedule_send_after = $this->calculateThrottledScheduleTime($this->throttle_interval);
            $task_id_from .= '@'.$this->schedule_send_after->format('U.u');
        } else {
            $this->schedule_send_after = $schedule_send_after;
        }

        if ($this->task_id_hash_options) {
            $this->task_id_from = $this->appendOptionsToTaskIdFrom($task_id_from ?? '');
        } else {
            $this->task_id_from = $task_id_from;
        }
    }

    /**
     * @param TBodyArray $body
     *
     * @return array{body: string, Content-Type: string}
     */
    private function encodeBodyOption(array $body): array
    {
        $hasSingleType = count($body) === 1;

        return match (true) {
            $hasSingleType && array_key_exists('json', $body) => [
                'body' => JSON::encode($body['json'], false),
                'Content-Type' => 'application/json',
            ],
            $hasSingleType && array_key_exists('form', $body) => [
                'body' => http_build_query($body['form']),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            default => throw new InvalidArgumentException('Invalid body type: '.implode(',', array_keys($body))),
        };
    }

    private function calculateThrottledScheduleTime(DateInterval $throttle_interval): DateTimeImmutable
    {
        // Round up the curent time to the end of the next bucketing window.
        // E.g. a task executed at 11:03:30 with a `PT5M` interval will be rounded up to 11:05:00.

        $bucket_seconds = $this->calculateIntervalSeconds($throttle_interval);
        $bucket_ends_ts = (int) ($bucket_seconds * ceil($this->_create_time->format('U.u') / $bucket_seconds));

        // Then add the throttle_delay_seconds to get the time the task should actually run.
        // So e.g. with the default 60 second delay, our 11:03:30 task will run at 11:06:00.
        // The delay just needs to be long enough to guarantee that anything that created a task at 11:04:59.999999 will
        // have completed / committed any work-in-progress by the time the deferred task is executed.
        return DateTimeImmutableFactory::atUnixSeconds($bucket_ends_ts + $this->throttle_delay_secs);
    }

    private function calculateIntervalSeconds(DateInterval $interval): int
    {
        $start = new DateTimeImmutable();
        $end = $start->add($interval);

        return $end->getTimestamp() - $start->getTimestamp();
    }

    private function appendOptionsToTaskIdFrom(string $task_id_from): string
    {
        $parts = [];
        if ($this->schedule_send_after instanceof DateTimeImmutable) {
            $parts[] = '@'.$this->schedule_send_after->format('U.u');
        }
        if ($this->query) {
            $parts[] = '?'.http_build_query($this->query);
        }
        if ($this->headers) {
            $parts[] = JSON::encode($this->headers);
        }

        return $task_id_from.\implode('', $parts);
    }

    /**
     * Return the fully-qualified task name (which must include the queue path) if any.
     */
    public function buildTaskName(string $queue_path): ?string
    {
        if ($this->task_id_from) {
            $id = hash('sha256', $this->task_id_from);
        } elseif ($this->task_id) {
            $id = $this->task_id;
        } else {
            return null;
        }

        return $queue_path.'/tasks/'.$id;
    }

    public function getBodyContent(): ?string
    {
        return $this->body;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getCustomHandlerUrl(): ?string
    {
        return $this->custom_handler_url;
    }

    /**
     * @return array<string, mixed>
     */
    public function getQuery(): array
    {
        return $this->query;
    }

    /**
     * @return TPartialCreateTaskOptions
     */
    public function getRawOptions(): array
    {
        return $this->_raw_options;
    }

    public function getScheduleSendAfter(): ?DateTimeImmutable
    {
        return $this->schedule_send_after;
    }

    /**
     * @phpstan-assert-if-true non-empty-array<string,mixed> $this->getQuery()
     */
    public function hasQuery(): bool
    {
        return $this->query !== [];
    }

    public function shouldThrowOnDuplicate(): bool
    {
        return $this->throw_on_duplicate;
    }

    /**
     * @param array<string,string> $headers
     */
    public function withHeaders(array $headers, bool $merge = true): CreateTaskOptions
    {
        $options = $this->getRawOptions();
        $options['headers'] = $merge
          ? [...($options['headers'] ?? []), ...$headers]
          : $headers;

        return new self(...$options);
    }
}
