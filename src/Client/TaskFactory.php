<?php

declare(strict_types=1);

namespace Ingenerator\CloudTasksWrapper\Client;

use DateTimeImmutable;
use Google\Cloud\Tasks\V2\HttpMethod;
use Google\Cloud\Tasks\V2\HttpRequest;
use Google\Cloud\Tasks\V2\OidcToken;
use Google\Cloud\Tasks\V2\Task;
use Google\Protobuf\Timestamp;
use Ingenerator\CloudTasksWrapper\TaskTypeConfig;
use Ingenerator\PHPUtils\DateTime\Clock\RealtimeClock;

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
        $options = $options
            ->withBodyEncoded()
            ->withThrottlingScheduled($this->clock->getDateTime())
            ->withTaskIdCalculated();

        // Note passing the array values through array_filter first - protobuf internally differentiates
        // between a field that is not present / undefined vs one that is explicitly set to null
        // and some fields don't have valid `null` values
        return new Task(array_filter(
            [
                'name' => $this->buildTaskName($task_type->getQueuePath(), $options),
                'http_request' => new HttpRequest(array_filter(
                    [
                        'url' => $this->buildHandlerUrl($options, $task_type),
                        'http_method' => HttpMethod::POST,
                        'oidc_token' => $this->oidcTokenUnlessAnonymous(
                            $task_type->getSignerEmail(),
                            $task_type->getCustomTokenAudience()
                        ),
                        'headers' => $options->headers,
                        'body' => $options->body,
                    ]
                )),
                'schedule_time' => $this->toTimestampOrNull($options->schedule_send_after),
            ]
        ));
    }

    private function buildTaskName(string $queue_path, CreateTaskOptions $options): ?string
    {
        if (!$options->task_id) {
            return null;
        }

        return $queue_path.'/tasks/'.$options->task_id;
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

    private function buildHandlerUrl(CreateTaskOptions $options, TaskTypeConfig $task_type): string
    {
        $handler_url = $options->custom_handler_url ?? $task_type->getHandlerUrl();
        if ($options->hasQuery()) {
            $handler_url .= '?'.http_build_query($options->query);
        }

        return $handler_url;
    }
}
