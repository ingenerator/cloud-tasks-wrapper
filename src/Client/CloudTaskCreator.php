<?php

namespace Ingenerator\CloudTasksWrapper\Client;

use Google\ApiCore\ApiException;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;
use Google\Rpc\Code;
use Ingenerator\CloudTasksWrapper\TaskTypeConfigProvider;
use Ingenerator\PHPUtils\DateTime\Clock\RealtimeClock;
use Psr\Log\LoggerInterface;

final class CloudTaskCreator implements TaskCreator
{
    private readonly CloudTasksClientInterface $client;

    public function __construct(
        CloudTasksClient|CloudTasksClientInterface $client,
        private readonly TaskTypeConfigProvider $task_config,
        private readonly LoggerInterface $logger,
        private readonly TaskFactory $task_factory = new TaskFactory(new RealtimeClock()),
    ) {
        $this->client = $client instanceof CloudTasksClientInterface
            ? $client
            : new CloudTasksClientAdapter($client);
    }

    public function create(string $task_type_name, ?CreateTaskOptions $options = null): string
    {
        $task_type = $this->task_config->getConfig($task_type_name);
        $options ??= new CreateTaskOptions();

        $task = $this->task_factory->createTask($task_type, $options);

        try {
            $result = $this->client->createTask(
                $task_type->getQueuePath(),
                $task,
                [
                    // Note that we set retrySettings based on the task type config (falling back to our custom global
                    // defaults). This is different to the default CloudTasksClient behaviour, which does not retry
                    // CreateTask calls as they are not guaranteed idempotent without a client-side name attribute.
                    // In our case they are because task handlers should already be written to be idempotent to cope
                    // with at-least-once delivery, so we can safely retry creating the task.
                    'retrySettings' => $task_type->getCreateRetrySettings(),
                ]
            );

            return $result->getName();
        } catch (ApiException $e) {
            if ($e->getCode() === Code::ALREADY_EXISTS && !$options->shouldThrowOnDuplicate()) {
                // This is an expected failure, we are using server-side-task-dedupe and the caller has asked
                // for us to silently ignore failures to create duplicates of tasks that have already been queued.
                return $task->getName();
            }

            $this->logger->error(
                'Failed to create cloud task: '.$e->getBasicMessage(),
                [
                    'exception' => $e,
                    'exception_metadata' => $e->getMetadata(),
                    'task_info' => [
                        'post_url' => $task->getHttpRequest()?->getUrl(),
                        'task_type' => $task_type,
                    ],
                ]
            );
            throw new TaskCreationFailedException(
                'Failed to create task: '.$e->getBasicMessage(),
                0,
                $e
            );
        }
    }
}
