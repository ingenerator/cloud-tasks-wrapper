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

/**
 * @internal
 */
final class TaskFactory
{
    public function __construct(
    ) {
    }

    public function createTask(TaskTypeConfig $task_type, CreateTaskOptions $options): Task
    {
        $handler_url = $options->getCustomHandlerUrl() ?? $task_type->getHandlerUrl();
        if ($options->hasQuery()) {
            $handler_url .= '?'.http_build_query($options->getQuery());
        }

        $task_name = $options->buildTaskName($task_type->getQueuePath());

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
                        'headers' => $options->getHeaders(),
                        'body' => $options->getBodyContent(),
                    ]
                )),
                'schedule_time' => $this->toTimestampOrNull($options->getScheduleSendAfter()),
            ]
        ));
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
