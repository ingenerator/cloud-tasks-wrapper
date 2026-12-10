<?php

namespace Ingenerator\CloudTasksWrapper\Client;

use DateInterval;
use DateTimeImmutable;
use Ingenerator\PHPUtils\DateTime\DateIntervalUtils;
use Ingenerator\PHPUtils\DateTime\DateTimeImmutableFactory;
use Ingenerator\PHPUtils\StringEncoding\JSON;
use InvalidArgumentException;
use LogicException;

use function array_keys;
use function ceil;
use function hash;
use function http_build_query;
use function implode;
use function str_contains;

/**
 * @phpstan-type TBodyArray array{json: array<mixed>}|array{form: array<string, mixed>}
 * @phpstan-type TPartialCreateTaskOptions array{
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
final readonly class CreateTaskOptions
{
    private const int DEFAULT_THROTTLE_DELAY_SECS = 60;

    /**
     * Create an instance.
     *
     * See the class property list for the allowed keys and documentation
     *
     * @param ?DateTimeImmutable $schedule_send_after Optionally specify when the task should first be executed.
     *                                                Cannot be used with $throttle_interval.
     *                                                Note that this is the earliest time Cloud Tasks will dispatch the task, it
     *                                                may be later if the queue is backlogged.
     * @param ?DateInterval $throttle_interval Optional, defer and throttle task execution to run on the provided interval.
     *                                         Use this where e.g. you want to queue a task on high-frequency changes but dedupe / group the
     *                                         executions together once the data for a given record has settled in some way. See main docs for
     *                                         details on usage.
     * @param ?int $throttle_delay_secs Number of seconds to delay execution after the end of a throttling window.
     *                                  Note this is only relevant in conjunction with throttle_interval.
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
     */
    public function __construct(
        // Task scheduling options
        public ?DateTimeImmutable $schedule_send_after = null,
        public ?DateInterval $throttle_interval = null,
        public ?int $throttle_delay_secs = null,

        // Task HTTP request properties
        public ?string $custom_handler_url = null,
        public array $query = [],
        public array $headers = [],
        public array|string|null $body = null,

        // Task ID / naming options
        public ?string $task_id = null,
        public ?string $task_id_from = null,
        public bool $task_id_hash_options = false,
        public bool $throw_on_duplicate = true,
    ) {
        if (is_array($body)) {
            $this->validateBodyOption($body);
        }

        if ($this->task_id && $this->task_id_from) {
            throw new InvalidArgumentException('Cannot set both task_id and task_id_from');
        }
        if ($this->task_id && $this->task_id_hash_options) {
            throw new InvalidArgumentException('Cannot set both task_id and task_id_hash_options');
        }

        if (str_contains($this->custom_handler_url ?? '', '?') && $this->query !== []) {
            throw new InvalidArgumentException(
                'Cannot set a query if your custom_handler_url already includes a querystring',
            );
        }

        if ($this->throttle_interval instanceof DateInterval) {
            if ($this->schedule_send_after instanceof DateTimeImmutable) {
                throw new InvalidArgumentException('Cannot set both schedule_send_after and throttle_interval');
            }
            if (!$this->task_id_from) {
                throw new InvalidArgumentException('Cannot set throttle_interval without task_id_from');
            }
        } elseif ($this->throttle_delay_secs !== null) {
            throw new InvalidArgumentException('Cannot use throttle_delay_secs without throttle_interval');
        }
    }

    /**
     * @param TBodyArray $body
     */
    private function validateBodyOption(array $body): void
    {
        if (count($body) !== 1) {
            throw new InvalidArgumentException('Invalid body type: '.implode(',', array_keys($body)));
        }

        $type = array_keys($body)[0];
        $value = array_shift($body);

        match ($type) {
            'form',
            'json' => is_array($value) || throw new InvalidArgumentException($type.' body must be an array'),
            default => throw new InvalidArgumentException('Invalid body type: '.$type),
        };
    }

    /**
     * @phpstan-assert-if-true non-empty-array<string,mixed> $this->query
     */
    public function hasQuery(): bool
    {
        return $this->query !== [];
    }

    public function shouldCalculateTaskId(): bool
    {
        return $this->task_id_from !== null || $this->task_id_hash_options;
    }

    public function withTaskIdCalculated(): CreateTaskOptions
    {
        if (is_array($this->body)) {
            throw new LogicException('Cannot calculate task ID with an array body; call withBodyEncoded() first');
        }

        if ($this->throttle_interval instanceof DateInterval) {
            throw new LogicException('Cannot calculate task ID with throttle_interval; call withThrottlingScheduled() first');
        }

        if (!$this->shouldCalculateTaskId()) {
            return $this;
        }

        $task_id_from = $this->task_id_from ?? '';
        if ($this->task_id_hash_options) {
            $parts = [];

            if ($this->schedule_send_after instanceof DateTimeImmutable) {
                $parts[] = '@'.$this->schedule_send_after->format('U.u');
            }

            if ($this->query !== []) {
                $parts[] = '?'.http_build_query($this->query);
            }

            if ($this->headers !== []) {
                $parts[] = JSON::encode($this->headers);
            }

            $task_id_from .= implode('', $parts);
        }

        if ($task_id_from === '') {
            return $this;
        }

        return $this->withOptions([
            'task_id' => hash('sha256', $task_id_from),
            'task_id_from' => null,
            'task_id_hash_options' => false,
        ]);
    }

    public function withThrottlingScheduled(DateTimeImmutable $now = new DateTimeImmutable()): CreateTaskOptions
    {
        if (!$this->throttle_interval instanceof DateInterval) {
            return $this;
        }

        // Round up the current time to the end of the next bucketing window.
        // E.g. a task executed at 11:03:30 with a `PT5M` interval will be rounded up to 11:05:00.
        $bucket_seconds = DateIntervalUtils::toSeconds($this->throttle_interval);
        $bucket_ends_ts = (int) ($bucket_seconds * ceil($now->format('U.u') / $bucket_seconds));

        // Then add the throttle delay to get the time the task should actually run.
        // So e.g. with the default 60 second delay, our 11:03:30 task will run at 11:06:00.
        // The delay just needs to be long enough to guarantee that anything that created a task at 11:04:59.999999 will
        // have completed / committed any work-in-progress by the time the deferred task is executed.
        $schedule_send_after = DateTimeImmutableFactory::atUnixSeconds($bucket_ends_ts + ($this->throttle_delay_secs ?? self::DEFAULT_THROTTLE_DELAY_SECS));

        return $this->withOptions([
            'schedule_send_after' => $schedule_send_after,
            'task_id_from' => $this->task_id_from.'@'.$schedule_send_after->format('U.u'),
            'throttle_interval' => null,
            'throttle_delay_secs' => null,
        ]);
    }

    public function withBodyEncoded(): CreateTaskOptions
    {
        if (!is_array($this->body)) {
            return $this;
        }

        $encoded = match (true) {
            isset($this->body['json']) => [
                'body' => JSON::encode($this->body['json'], false),
                'Content-Type' => 'application/json',
            ],
            isset($this->body['form']) => [
                'body' => http_build_query($this->body['form']),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
        };

        return $this->withOptions([
            'headers' => [
                // Not using `->withHeaders` because we only want to set the header if not already present
                'Content-Type' => $encoded['Content-Type'],
                ...$this->headers,
            ],
            'body' => $encoded['body'],
        ]);
    }

    /**
     * @param array<string,string> $headers
     */
    public function withHeaders(array $headers, bool $merge = true): CreateTaskOptions
    {
        return $this->withOptions([
            'headers' => $merge
              ? [...$this->headers, ...$headers]
              : $headers,
        ]);
    }

    /**
     * @param TPartialCreateTaskOptions $extraOptions
     */
    public function withOptions(array $extraOptions): CreateTaskOptions
    {
        return new self(...[
            ...(array) $this,
            ...$extraOptions,
        ]);
    }
}
