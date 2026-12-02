<?php

namespace Ingenerator\CloudTasksWrapper\Client;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

use function array_keys;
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
final readonly class CreateTaskOptions
{
    /**
     * @var TPartialCreateTaskOptions
     */
    private array $_raw_options;

    public int $throttle_delay_secs;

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
        public ?DateTimeImmutable $schedule_send_after = null,
        public ?DateInterval $throttle_interval = null,
        ?int $throttle_delay_secs = null,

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

        // Internal / testing params
        public DateTimeImmutable $_create_time = new DateTimeImmutable(),
    ) {
        $this->_raw_options = get_defined_vars();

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
                'Cannot set a query if your custom_handler_url already includes a querystring'
            );
        }

        if ($throttle_delay_secs !== null && !$this->throttle_interval) {
            // Only matters if they set it explicitly so we check $options not the property which has a default
            throw new InvalidArgumentException('Cannot use throttle_delay_secs without throttle_interval');
        }
        $this->throttle_delay_secs = $throttle_delay_secs ?? 60;

        if ($this->throttle_interval instanceof DateInterval) {
            if ($this->schedule_send_after instanceof DateTimeImmutable) {
                throw new InvalidArgumentException('Cannot set both schedule_send_after and throttle_interval');
            }
            if (!$this->task_id_from) {
                throw new InvalidArgumentException('Cannot set throttle_interval without task_id_from');
            }
        }
    }

    /**
     * @param TBodyArray $body
     */
    private function validateBodyOption(array $body): void
    {
        $keys = array_keys($body);
        if ($keys !== ['form'] && $keys !== ['json']) {
            throw new InvalidArgumentException('Invalid body type: '.implode(',', $keys));
        }
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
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
