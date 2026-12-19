<?php

declare(strict_types=1);

namespace HookBridge;

require_once __DIR__ . '/Response/ParityResponses.php';

use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use HookBridge\Exception\AuthenticationException;
use HookBridge\Exception\HookBridgeException;
use HookBridge\Exception\IdempotencyException;
use HookBridge\Exception\NotFoundException;
use HookBridge\Exception\RateLimitException;
use HookBridge\Exception\ReplayLimitException;
use HookBridge\Exception\ValidationException;
use HookBridge\Response\APIKey;
use HookBridge\Response\APIKeyWithSecret;
use HookBridge\Response\AttemptRecord;
use HookBridge\Response\AttemptsResponse;
use HookBridge\Response\CreateEndpointResponse;
use HookBridge\Response\DLQResponse;
use HookBridge\Response\Endpoint;
use HookBridge\Response\EndpointSummary;
use HookBridge\Response\Event;
use HookBridge\Response\EventDetail;
use HookBridge\Response\EventMessage;
use HookBridge\Response\EventSubscriptions;
use HookBridge\Response\EventType;
use HookBridge\Response\EventTypeGroup;
use HookBridge\Response\ListEventsResponse;
use HookBridge\Response\ListEventTypesResponse;
use HookBridge\Response\RecoverJob;
use HookBridge\Response\RecoverJobStarted;
use HookBridge\Response\SendEventResponse;
use HookBridge\Response\SendTestEventResponse;
use HookBridge\Response\UpdateEndpointResponse;
use HookBridge\Response\InboundMessage;
use HookBridge\Response\ListEndpointsResponse;
use HookBridge\Response\HealthResponse;
use HookBridge\Response\LogsResponse;
use HookBridge\Response\Message;
use HookBridge\Response\MessageSummary;
use HookBridge\Response\Metrics;
use HookBridge\Response\ListMessageActionsResponse;
use HookBridge\Response\MessageAction;
use HookBridge\Response\ReplayAllDryRunResponse;
use HookBridge\Response\ReplayAllMessagesResponse;
use HookBridge\Response\ReplayBatchMessagesResponse;
use HookBridge\Response\CreateSigningKeyResponse;
use HookBridge\Response\SigningKey;
use HookBridge\Response\Subscription;
use HookBridge\Response\SubscriptionLimits;
use HookBridge\Response\SubscriptionUsage;
use HookBridge\Response\SendResponse;
use HookBridge\Response\CreateInboundEndpointResponse as InboundEndpointCreatedResponse;
use HookBridge\Response\ActorLookupResult;
use HookBridge\Response\DeleteAllResult;
use HookBridge\Response\DeleteBatchItemResult;
use HookBridge\Response\DeleteBatchResult;
use HookBridge\Response\DeleteEventBatchItemResult;
use HookBridge\Response\DeleteEventBatchResult;
use HookBridge\Response\DeleteEventResult;
use HookBridge\Response\DeleteMessageResult;
use HookBridge\Response\DeletePartialError;
use HookBridge\Response\DeletePullEventsAllResult;
use HookBridge\Response\DeleteResult;
use HookBridge\Response\ExportRecord;
use HookBridge\Response\InboundEndpoint;
use HookBridge\Response\InboundEndpointSummary;
use HookBridge\Response\InboundLogsResponse;
use HookBridge\Response\InboundMetrics;
use HookBridge\Response\InboundRejection;
use HookBridge\Response\InboundRejectionsResponse;
use HookBridge\Response\UsageHistoryResponse;
use HookBridge\Response\InvoicesResponse;
use HookBridge\Response\ListenInboundEndpointResponse;
use HookBridge\Response\ListenMessage;
use HookBridge\Response\ListInboundEndpointsResponse;
use HookBridge\Response\PauseState;
use HookBridge\Response\PullEndpoint;
use HookBridge\Response\PullEndpointCounts;
use HookBridge\Response\PullEndpointSummary;
use HookBridge\Response\CreatePullEndpointResponse;
use HookBridge\Response\ListPullEndpointsResponse;
use HookBridge\Response\PullEventSummary;
use HookBridge\Response\PullEventDetail;
use HookBridge\Response\ListPullEventsResponse;
use HookBridge\Response\AckPullEventsResponse;
use HookBridge\Response\PullLogEntry;
use HookBridge\Response\PullLogsResponse;
use HookBridge\Response\PullTimingBreakdown;
use HookBridge\Response\PullTimeSeriesBucket;
use HookBridge\Response\PullTimeSeriesMetrics;
use HookBridge\Response\TimeSeriesBucket;
use HookBridge\Response\TimeSeriesMetrics;
use HookBridge\Response\UpdateResult;

/**
 * HookBridge API client.
 *
 * @example
 * $client = new HookBridge('hb_live_xxxxxxxxxxxxxxxxxxxx');
 *
 * // Create an endpoint
 * $endpoint = $client->createEndpoint(url: 'https://customer.app/webhooks');
 *
 * // Send a webhook
 * $result = $client->send(
 *     endpointId: $endpoint->id,
 *     payload: ['event' => 'order.created', 'order_id' => '12345']
 * );
 * echo $result->messageId;
 */
class HookBridge
{
    private const DEFAULT_BASE_URL = 'https://api.hookbridge.io';
    private const DEFAULT_SEND_URL = 'https://send.hookbridge.io';
    private const DEFAULT_TIMEOUT = 30.0;
    private const DEFAULT_RETRIES = 3;
    public const VERSION = '3.0.1';
    private const USER_AGENT = 'hookbridge-php/' . self::VERSION;

    private Client $client;
    private Client $sendClient;
    private Client $publicClient;
    private string $baseUrl;
    private string $sendUrl;
    private int $retries;

    /**
     * Create a new HookBridge client.
     *
     * @param string $apiKey Your HookBridge API key (starts with hb_live_ or hb_test_)
     * @param string|null $baseUrl Base URL for the management API (default: https://api.hookbridge.io)
     * @param string|null $sendUrl Base URL for the webhook send API (default: https://send.hookbridge.io)
     * @param float $timeout Request timeout in seconds (default: 30)
     * @param int $retries Number of retries for failed requests (default: 3)
     * @param string|null $clientName Optional self-reported client name sent as X-Hookbridge-Client and recorded in the audit trail of replay, retry and cancel actions (printable ASCII, the server truncates to 200 bytes; not authenticated)
     *
     * @throws ValidationException If API key is empty or clientName contains non-printable or non-ASCII characters
     */
    public function __construct(
        string $apiKey,
        ?string $baseUrl = null,
        ?string $sendUrl = null,
        float $timeout = self::DEFAULT_TIMEOUT,
        int $retries = self::DEFAULT_RETRIES,
        ?string $clientName = null,
    ) {
        if (empty($apiKey)) {
            throw new ValidationException('API key is required');
        }
        self::assertValidClientName($clientName);

        $this->baseUrl = rtrim($baseUrl ?? getenv('HOOKBRIDGE_BASE_URL') ?: self::DEFAULT_BASE_URL, '/');
        $this->sendUrl = rtrim($sendUrl ?? getenv('HOOKBRIDGE_SEND_URL') ?: self::DEFAULT_SEND_URL, '/');
        $this->retries = $retries;

        $commonHeaders = [
            'Authorization' => "Bearer {$apiKey}",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => self::USER_AGENT,
        ];
        if ($clientName !== null && $clientName !== '') {
            $commonHeaders['X-Hookbridge-Client'] = $clientName;
        }

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'timeout' => $timeout,
            'headers' => $commonHeaders,
        ]);

        $this->sendClient = new Client([
            'base_uri' => $this->sendUrl,
            'timeout' => $timeout,
            'headers' => $commonHeaders,
        ]);

        $publicHeaders = $commonHeaders;
        unset($publicHeaders['Authorization']);
        $this->publicClient = new Client([
            'base_uri' => $this->baseUrl,
            'timeout' => $timeout,
            'headers' => $publicHeaders,
        ]);
    }

    private static function assertValidClientName(?string $clientName): void
    {
        if ($clientName !== null && $clientName !== '' && preg_match('/^[\x20-\x7E]+$/D', $clientName) !== 1) {
            throw new ValidationException('clientName must contain only printable ASCII characters');
        }
    }

    /**
     * @return array<string, string>
     */
    private function clientNameHeaders(?string $clientName): array
    {
        self::assertValidClientName($clientName);
        return $clientName !== null && $clientName !== '' ? ['X-Hookbridge-Client' => $clientName] : [];
    }

    /**
     * Send a webhook for delivery.
     *
     * @param string $endpointId ID of the endpoint to deliver to (e.g., "ep_550e8400e29b41d4a716446655440000")
     * @param array<string, mixed> $payload JSON payload to send (max 1 MB)
     * @param array<string, string>|null $headers Optional custom headers to include
     * @param string|null $idempotencyKey Optional key to prevent duplicate sends
     * @param int|null $retentionHours Optional per-message payload retention override in hours
     *
     * @return SendResponse
     *
     * @throws HookBridgeException
     */
    public function send(
        string $endpointId,
        array $payload,
        ?array $headers = null,
        ?string $idempotencyKey = null,
        ?int $retentionHours = null,
    ): SendResponse {
        $body = [
            'endpoint_id' => $endpointId,
            'payload' => $this->jsonObject($payload),
        ];

        if ($headers !== null) {
            $body['headers'] = $this->jsonObject($headers);
        }

        if ($idempotencyKey !== null) {
            $body['idempotency_key'] = $idempotencyKey;
        }

        if ($retentionHours !== null) {
            $body['retention_hours'] = $retentionHours;
        }

        $response = $this->requestSend('POST', '/v1/webhooks/send', $body);
        $data = $response['data'];

        return new SendResponse(
            messageId: $data['message_id'],
            status: $data['status'],
        );
    }

    /**
     * Send an event by type. Without an endpoint the event is delivered to every endpoint whose
     * subscriptions match.
     *
     * @param string $eventType Event type name (e.g., "order.created")
     * @param array<string, mixed> $payload JSON payload to send (max 1 MB)
     * @param string|null $endpointId Deliver to this endpoint only
     * @param array<string, string>|null $headers Optional custom headers to include
     * @param string|null $idempotencyKey Optional key to prevent duplicate sends
     * @param int|null $retentionHours Optional per-message payload retention override in hours
     *
     * @return SendEventResponse
     *
     * @throws HookBridgeException
     */
    public function sendEvent(
        string $eventType,
        array $payload,
        ?string $endpointId = null,
        ?array $headers = null,
        ?string $idempotencyKey = null,
        ?int $retentionHours = null,
    ): SendEventResponse {
        $body = [
            'event_type' => $eventType,
            'payload' => $this->jsonObject($payload),
        ];

        if ($endpointId !== null) {
            $body['endpoint_id'] = $endpointId;
        }
        if ($headers !== null) {
            $body['headers'] = $headers;
        }
        if ($idempotencyKey !== null) {
            $body['idempotency_key'] = $idempotencyKey;
        }
        if ($retentionHours !== null) {
            $body['retention_hours'] = $retentionHours;
        }

        $data = $this->requestSend('POST', '/v1/webhooks/send', $body)['data'];

        return new SendEventResponse(
            eventId: $data['event_id'],
            eventType: $data['event_type'],
            status: $data['status'],
            messageId: $data['message_id'] ?? null,
        );
    }

    /**
     * Create an event type.
     *
     * @param string $name Lowercase letters, digits, "_", "-" and "." as separator
     * @param array<string, mixed>|null $schema JSON Schema object (parse-checked only)
     * @param mixed $samplePayload Example payload
     *
     * @throws HookBridgeException
     */
    public function createEventType(
        string $name,
        ?string $description = null,
        ?string $group = null,
        ?array $schema = null,
        mixed $samplePayload = null,
        ?bool $deprecated = null,
        ?bool $public = null,
    ): EventType {
        $body = ['name' => $name];

        if ($description !== null) {
            $body['description'] = $description;
        }
        if ($group !== null) {
            $body['group'] = $group;
        }
        if ($schema !== null) {
            $body['schema'] = $this->jsonObject($schema);
        }
        if ($samplePayload !== null) {
            $body['sample_payload'] = $this->jsonObject($samplePayload);
        }
        if ($deprecated !== null) {
            $body['deprecated'] = $deprecated;
        }
        if ($public !== null) {
            $body['public'] = $public;
        }

        return $this->parseEventType($this->request('POST', '/v1/event-types', $body)['data']);
    }

    /**
     * List event types, ordered by name.
     *
     * @param int|null $limit Maximum results to return (1-1000, default 50)
     * @param string|null $cursor Pagination cursor from previous response
     * @param string|null $group Only types in this group
     * @param string|null $namePrefix Only types whose name starts with this prefix
     * @param bool|null $includeArchived Include archived types
     *
     * @throws HookBridgeException
     */
    public function listEventTypes(
        ?int $limit = null,
        ?string $cursor = null,
        ?string $group = null,
        ?string $namePrefix = null,
        ?bool $includeArchived = null,
    ): ListEventTypesResponse {
        $params = [];

        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        if ($group !== null) {
            $params['group'] = $group;
        }
        if ($namePrefix !== null) {
            $params['name_prefix'] = $namePrefix;
        }
        if ($includeArchived !== null) {
            $params['include_archived'] = $includeArchived ? 'true' : 'false';
        }

        $response = $this->request('GET', '/v1/event-types' . $this->queryString($params));
        $nextCursor = ($response['meta']['next_cursor'] ?? '') !== '' ? $response['meta']['next_cursor'] : null;

        return new ListEventTypesResponse(
            eventTypes: array_map(fn(array $t) => $this->parseEventType($t), $response['data']),
            hasMore: $nextCursor !== null,
            nextCursor: $nextCursor,
        );
    }

    /**
     * Get one event type by name (archived types are returned too).
     *
     * @throws HookBridgeException
     */
    public function getEventType(string $name): EventType
    {
        return $this->parseEventType($this->request('GET', $this->eventTypePath($name))['data']);
    }

    /**
     * Update an event type. Keys are API field names (description, group, schema, sample_payload,
     * deprecated, public). Omitted keys are unchanged; null clears group, schema and sample_payload.
     *
     * @param array<string, mixed> $attributes
     *
     * @throws HookBridgeException
     */
    public function updateEventType(string $name, array $attributes): EventType
    {
        foreach (['schema', 'sample_payload'] as $key) {
            if (isset($attributes[$key])) {
                $attributes[$key] = $this->jsonObject($attributes[$key]);
            }
        }

        return $this->parseEventType($this->request('PATCH', $this->eventTypePath($name), $attributes)['data']);
    }

    /**
     * Archive an event type. Nothing is deleted; the type stays readable.
     *
     * @throws HookBridgeException
     */
    public function archiveEventType(string $name): EventType
    {
        return $this->parseEventType($this->request('DELETE', $this->eventTypePath($name))['data']);
    }

    /**
     * Restore an archived event type.
     *
     * @throws HookBridgeException
     */
    public function unarchiveEventType(string $name): EventType
    {
        return $this->parseEventType($this->request('POST', $this->eventTypePath($name) . '/unarchive')['data']);
    }

    /**
     * List the event type group names in use, with the number of active types in each.
     *
     * @return EventTypeGroup[]
     *
     * @throws HookBridgeException
     */
    public function listEventTypeGroups(): array
    {
        $response = $this->request('GET', '/v1/event-type-groups');

        return array_map(
            static fn(array $g) => new EventTypeGroup(name: $g['name'], count: $g['count']),
            $response['data'],
        );
    }

    /**
     * List events created by sends that used an event type, newest first.
     *
     * @param int|null $limit Maximum results to return (1-500, default 50)
     * @param string|null $cursor Pagination cursor from previous response
     * @param string|null $eventType Only events of this type
     * @param DateTimeImmutable|string|null $since Only events created at or after this time
     * @param DateTimeImmutable|string|null $until Only events created before this time
     *
     * @throws HookBridgeException
     */
    public function listEvents(
        ?int $limit = null,
        ?string $cursor = null,
        ?string $eventType = null,
        DateTimeImmutable|string|null $since = null,
        DateTimeImmutable|string|null $until = null,
    ): ListEventsResponse {
        $params = [];

        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        if ($eventType !== null) {
            $params['event_type'] = $eventType;
        }
        if ($since !== null) {
            $params['since'] = $this->formatTime($since);
        }
        if ($until !== null) {
            $params['until'] = $this->formatTime($until);
        }

        $response = $this->request('GET', '/v1/events' . $this->queryString($params));
        $nextCursor = ($response['meta']['next_cursor'] ?? '') !== '' ? $response['meta']['next_cursor'] : null;

        return new ListEventsResponse(
            events: array_map(fn(array $e) => $this->parseEvent($e), $response['data']),
            hasMore: $response['meta']['has_more'] ?? false,
            nextCursor: $nextCursor,
        );
    }

    /**
     * Get one event with its fanned-out messages.
     *
     * @param int|null $messagesLimit Maximum messages to return (1-500, default 100)
     * @param string|null $messagesCursor Cursor from messagesNextCursor of the previous response
     *
     * @throws HookBridgeException
     */
    public function getEvent(string $eventId, ?int $messagesLimit = null, ?string $messagesCursor = null): EventDetail
    {
        $params = [];

        if ($messagesLimit !== null) {
            $params['messages_limit'] = (string) $messagesLimit;
        }
        if ($messagesCursor !== null) {
            $params['messages_cursor'] = $messagesCursor;
        }

        $data = $this->request('GET', '/v1/events/' . rawurlencode($eventId) . $this->queryString($params))['data'];

        return new EventDetail(
            id: $data['id'],
            projectId: $data['project_id'],
            eventType: $data['event_type'],
            payloadSha256: $data['payload_sha256'],
            contentType: $data['content_type'],
            sizeBytes: $data['size_bytes'],
            fanoutStatus: $data['fanout_status'],
            matchedCount: $data['matched_count'],
            createdAt: new DateTimeImmutable($data['created_at']),
            payloadAvailable: $data['payload_available'],
            messages: array_map(
                static fn(array $m) => new EventMessage(
                    id: $m['id'],
                    endpointId: $m['endpoint_id'],
                    status: $m['status'],
                    attemptCount: $m['attempt_count'],
                    createdAt: new DateTimeImmutable($m['created_at']),
                    nextAttemptAt: isset($m['next_attempt_at']) ? new DateTimeImmutable($m['next_attempt_at']) : null,
                    deletedAt: isset($m['deleted_at']) ? new DateTimeImmutable($m['deleted_at']) : null,
                ),
                $data['messages'] ?? [],
            ),
            messagesHasMore: $data['messages_has_more'] ?? false,
            headers: $data['headers'] ?? null,
            idempotencyKey: $data['idempotency_key'] ?? null,
            retentionHours: $data['retention_hours'] ?? null,
            targetEndpointId: $data['target_endpoint_id'] ?? null,
            fannedOutAt: isset($data['fanned_out_at']) ? new DateTimeImmutable($data['fanned_out_at']) : null,
            deletedAt: isset($data['deleted_at']) ? new DateTimeImmutable($data['deleted_at']) : null,
            payloadUrl: $data['payload_url'] ?? null,
            messagesNextCursor: ($data['messages_next_cursor'] ?? '') !== '' ? $data['messages_next_cursor'] : null,
            statusCounts: $data['status_counts'] ?? [],
        );
    }

    /**
     * Delete an event and all of its messages. Deleting an already deleted event succeeds.
     *
     * @throws HookBridgeException
     */
    public function deleteEvent(string $eventId): void
    {
        $this->request('DELETE', '/v1/events/' . rawurlencode($eventId));
    }

    /**
     * Start a job that gives an endpoint the events it missed in a time window.
     *
     * @param DateTimeImmutable|string $since Start of the window (must be within plan retention)
     * @param DateTimeImmutable|string|null $until End of the window (defaults to now)
     *
     * @throws HookBridgeException
     */
    public function recoverEndpoint(
        string $endpointId,
        DateTimeImmutable|string $since,
        DateTimeImmutable|string|null $until = null,
    ): RecoverJobStarted {
        $body = ['since' => $this->formatTime($since)];

        if ($until !== null) {
            $body['until'] = $this->formatTime($until);
        }

        $data = $this->request('POST', '/v1/endpoints/' . rawurlencode($endpointId) . '/recover', $body)['data'];

        return new RecoverJobStarted(recoverJobId: $data['recover_job_id'], status: $data['status']);
    }

    /**
     * Get the status of a recover job.
     *
     * @throws HookBridgeException
     */
    public function getRecoverJob(string $endpointId, string $jobId): RecoverJob
    {
        $data = $this->request('GET', '/v1/endpoints/' . rawurlencode($endpointId) . '/recover/' . rawurlencode($jobId))['data'];

        return new RecoverJob(
            recoverJobId: $data['recover_job_id'],
            endpointId: $data['endpoint_id'],
            status: $data['status'],
            createdCount: $data['created_count'],
            requeuedCount: $data['requeued_count'],
            since: new DateTimeImmutable($data['since']),
            until: new DateTimeImmutable($data['until']),
            createdAt: new DateTimeImmutable($data['created_at']),
            finishedAt: isset($data['finished_at']) ? new DateTimeImmutable($data['finished_at']) : null,
        );
    }

    /**
     * Send one test message of an existing event type to an endpoint.
     *
     * @param array<string, mixed>|null $payload Defaults to the event type's sample payload
     *
     * @throws HookBridgeException
     */
    public function sendTestEvent(string $endpointId, string $eventType, ?array $payload = null): SendTestEventResponse
    {
        $body = ['event_type' => $eventType];

        if ($payload !== null) {
            $body['payload'] = $this->jsonObject($payload);
        }

        $data = $this->request('POST', '/v1/endpoints/' . rawurlencode($endpointId) . '/test', $body)['data'];

        return new SendTestEventResponse(
            messageId: $data['message_id'],
            status: $data['status'],
            eventType: $data['event_type'],
            isTest: $data['is_test'],
        );
    }

    /**
     * Get details for a specific message.
     *
     * @param string $messageId The message ID to retrieve
     *
     * @return Message
     *
     * @throws HookBridgeException
     */
    public function getMessage(string $messageId): Message
    {
        $response = $this->request('GET', "/v1/messages/{$messageId}");
        return $this->parseMessage($response['data']);
    }

    /**
     * Replay a message for redelivery.
     *
     * @param string $messageId The message ID to replay
     *
     * @param string|null $clientName Per-call X-Hookbridge-Client override (printable ASCII)
     *
     * @return SendResponse The message ID and new status; status is '' if the server returned no body
     *
     * @throws HookBridgeException
     */
    public function replay(string $messageId, ?string $clientName = null): SendResponse
    {
        return $this->messageActionResponse($messageId, "/v1/messages/{$messageId}/replay", $clientName);
    }

    private function messageActionResponse(string $messageId, string $path, ?string $clientName): SendResponse
    {
        $response = $this->request('POST', $path, null, $this->clientNameHeaders($clientName));
        $data = $response['data'] ?? [];

        return new SendResponse(
            messageId: $data['message_id'] ?? $messageId,
            status: $data['status'] ?? '',
            message: $response['message'] ?? null,
        );
    }

    public function getMessageAttempts(string $messageId): AttemptsResponse
    {
        $response = $this->request('GET', "/v1/messages/{$messageId}/attempts");

        return new AttemptsResponse(
            attempts: array_map(fn(array $attempt) => $this->parseAttemptRecord($attempt), $response['data']),
            hasMore: $response['meta']['has_more'],
        );
    }

    /**
     * Cancel a pending retry.
     *
     * @param string $messageId The message ID to cancel
     *
     * @param string|null $clientName Per-call X-Hookbridge-Client override (printable ASCII)
     *
     * @return SendResponse The message ID and new status; status is '' if the server returned no body
     *
     * @throws HookBridgeException
     */
    public function cancelRetry(string $messageId, ?string $clientName = null): SendResponse
    {
        return $this->messageActionResponse($messageId, "/v1/messages/{$messageId}/cancel", $clientName);
    }

    /**
     * Trigger an immediate retry for a pending message.
     *
     * @param string $messageId The message ID to retry
     *
     * @param string|null $clientName Per-call X-Hookbridge-Client override (printable ASCII)
     *
     * @return SendResponse The message ID and new status; status is '' if the server returned no body
     *
     * @throws HookBridgeException
     */
    public function retryNow(string $messageId, ?string $clientName = null): SendResponse
    {
        return $this->messageActionResponse($messageId, "/v1/messages/{$messageId}/retry-now", $clientName);
    }

    public function replayAllMessages(string $status, ?string $endpointId = null, ?int $limit = null, ?string $clientName = null): ReplayAllMessagesResponse
    {
        $params = ['status' => $status];
        if ($endpointId !== null) {
            $params['endpoint_id'] = $endpointId;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }

        $response = $this->request('POST', '/v1/messages/replay-all?' . http_build_query($params), null, $this->clientNameHeaders($clientName));
        $data = $response['data'];

        return new ReplayAllMessagesResponse(
            replayed: $data['replayed'],
            failed: $data['failed'],
            stuck: $data['stuck'],
            replayedMessageIds: $data['replayed_message_ids'] ?? [],
            stuckMessageIds: $data['stuck_message_ids'] ?? [],
            message: $response['message'] ?? null,
        );
    }

    public function replayAllMessagesDryRun(string $status, ?string $endpointId = null, ?int $limit = null): ReplayAllDryRunResponse
    {
        $params = ['status' => $status];
        if ($endpointId !== null) {
            $params['endpoint_id'] = $endpointId;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        $params['dry_run'] = 'true';

        $data = $this->request('POST', '/v1/messages/replay-all?' . http_build_query($params))['data'];

        return new ReplayAllDryRunResponse(wouldReplay: $data['would_replay']);
    }

    public function listMessageActions(string $messageId, ?string $cursor = null, ?int $limit = null): ListMessageActionsResponse
    {
        return $this->fetchMessageActions('/v1/messages/' . rawurlencode($messageId) . '/actions', $cursor, $limit);
    }

    public function replayBatchMessages(array $messageIds, ?string $clientName = null): ReplayBatchMessagesResponse
    {
        $response = $this->request('POST', '/v1/messages/replay-batch', ['message_ids' => $messageIds], $this->clientNameHeaders($clientName));
        $data = $response['data'];

        return new ReplayBatchMessagesResponse(
            replayed: $data['replayed'],
            failed: $data['failed'],
            stuck: $data['stuck'],
            results: array_map(
                static fn(array $result) => new \HookBridge\Response\ReplayBatchResult(
                    messageId: $result['message_id'],
                    status: $result['status'],
                    error: $result['error'] ?? null,
                    errorCode: $result['error_code'] ?? null,
                ),
                $data['results'] ?? [],
            ),
            message: $response['message'] ?? null,
        );
    }

    /**
     * Query delivery logs with optional filters.
     *
     * @param string|null $status Filter by message status
     * @param DateTimeImmutable|string|null $startTime Filter messages created after this time
     * @param DateTimeImmutable|string|null $endTime Filter messages created before this time
     * @param int|null $limit Maximum results to return (1-500, default 50)
     * @param string|null $cursor Pagination cursor from previous response
     * @param string|null $endpointId Filter by endpoint ID (e.g., "ep_550e8400e29b41d4a716446655440000")
     *
     * @return LogsResponse
     *
     * @throws HookBridgeException
     */
    public function getLogs(
        ?string $status = null,
        DateTimeImmutable|string|null $startTime = null,
        DateTimeImmutable|string|null $endTime = null,
        ?int $limit = null,
        ?string $cursor = null,
        ?string $endpointId = null,
    ): LogsResponse {
        $params = [];

        if ($status !== null) {
            $params['status'] = $status;
        }
        if ($startTime !== null) {
            $params['start_time'] = $startTime instanceof DateTimeImmutable
                ? $startTime->format('c')
                : $startTime;
        }
        if ($endTime !== null) {
            $params['end_time'] = $endTime instanceof DateTimeImmutable
                ? $endTime->format('c')
                : $endTime;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        if ($endpointId !== null) {
            $params['endpoint_id'] = $endpointId;
        }

        $path = '/v1/logs';
        if (!empty($params)) {
            $path .= '?' . http_build_query($params);
        }

        $response = $this->request('GET', $path);

        return new LogsResponse(
            messages: array_map(
                fn(array $m) => $this->parseMessageSummary($m),
                $response['data']
            ),
            hasMore: $response['meta']['has_more'],
            nextCursor: $response['meta']['next_cursor'] ?? null,
        );
    }

    /**
     * Get aggregated delivery metrics.
     *
     * @param string $window Time window for aggregation (1h, 24h, 7d, 30d)
     *
     * @return Metrics
     *
     * @throws HookBridgeException
     */
    public function getMetrics(string $window = '24h', ?string $endpointId = null): Metrics
    {
        $params = ['window' => $window];
        if ($endpointId !== null) {
            $params['endpoint_id'] = $endpointId;
        }
        $response = $this->request('GET', '/v1/metrics?' . http_build_query($params));
        $data = $response['data'];

        return new Metrics(
            window: $data['window'],
            totalMessages: $data['total_messages'],
            succeeded: $data['succeeded'],
            failed: $data['failed'],
            retries: $data['retries'],
            successRate: $data['success_rate'],
            avgLatencyMs: $data['avg_latency_ms'],
            avgDeliveryTimeMs: $data['avg_delivery_time_ms'] ?? null,
            avgQueueWaitMs: $data['avg_queue_wait_ms'] ?? null,
        );
    }

    /**
     * Get delivery time-series metrics.
     *
     * @param string $window Time window for aggregation (1h, 24h, 7d, 30d)
     * @param string|null $endpointId Optional endpoint ID to scope the metrics
     *
     * @return TimeSeriesMetrics
     *
     * @throws HookBridgeException
     */
    public function getTimeseriesMetrics(string $window = '24h', ?string $endpointId = null): TimeSeriesMetrics
    {
        $params = ['window' => $window];
        if ($endpointId !== null) {
            $params['endpoint_id'] = $endpointId;
        }
        $data = $this->request('GET', '/v1/metrics/timeseries?' . http_build_query($params))['data'];

        return new TimeSeriesMetrics(
            window: $data['window'],
            buckets: array_map(
                static fn(array $bucket) => new TimeSeriesBucket(
                    timestamp: new DateTimeImmutable($bucket['timestamp']),
                    succeeded: $bucket['succeeded'],
                    failed: $bucket['failed'],
                    retrying: $bucket['retrying'],
                    total: $bucket['total'],
                    avgLatencyMs: $bucket['avg_latency_ms'],
                ),
                $data['buckets'] ?? [],
            ),
        );
    }

    /**
     * List messages in the Dead Letter Queue.
     *
     * @param int|null $limit Maximum results to return (1-1000, default 100)
     * @param string|null $cursor Pagination cursor from previous response
     *
     * @return DLQResponse
     *
     * @throws HookBridgeException
     */
    public function getDLQMessages(?int $limit = null, ?string $cursor = null): DLQResponse
    {
        $params = [];

        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }

        $path = '/v1/dlq/messages';
        if (!empty($params)) {
            $path .= '?' . http_build_query($params);
        }

        $response = $this->request('GET', $path);
        $data = $response['data'];

        return new DLQResponse(
            messages: array_map(
                fn(array $m) => $this->parseMessageSummary($m),
                $data['messages'] ?? []
            ),
            hasMore: $data['has_more'],
            nextCursor: $data['next_cursor'] ?? null,
        );
    }

    /**
     * Replay a message from the Dead Letter Queue.
     *
     * @param string $messageId The message ID to replay
     *
     * @param string|null $clientName Per-call X-Hookbridge-Client override (printable ASCII)
     *
     * @return SendResponse The message ID and new status; status is '' if the server returned no body
     *
     * @throws HookBridgeException
     */
    public function replayFromDLQ(string $messageId, ?string $clientName = null): SendResponse
    {
        return $this->messageActionResponse($messageId, "/v1/dlq/replay/{$messageId}", $clientName);
    }

    /**
     * List all API keys for the project.
     *
     * @return APIKey[]
     *
     * @throws HookBridgeException
     */
    public function listAPIKeys(): array
    {
        $response = $this->request('GET', '/v1/api-keys');

        return array_map(
            fn(array $key) => new APIKey(
                keyId: $key['key_id'],
                prefix: $key['prefix'],
                createdAt: $key['created_at'],
                label: $key['label'] ?? null,
                lastUsedAt: $key['last_used_at'] ?? null,
            ),
            $response['data']
        );
    }

    /**
     * Create a new API key.
     *
     * @param string $mode Key mode ('live' or 'test')
     * @param string|null $label Optional human-readable label
     *
     * @return APIKeyWithSecret
     *
     * @throws HookBridgeException
     */
    public function createAPIKey(string $mode, ?string $label = null): APIKeyWithSecret
    {
        $body = ['mode' => $mode];

        if ($label !== null) {
            $body['label'] = $label;
        }

        $response = $this->request('POST', '/v1/api-keys', $body);
        $data = $response['data'];

        return new APIKeyWithSecret(
            keyId: $data['key_id'],
            key: $data['key'],
            prefix: $data['prefix'],
            createdAt: $data['created_at'],
            label: $data['label'] ?? null,
        );
    }

    /**
     * Delete an API key.
     *
     * @param string $keyId The API key ID to delete
     *
     * @return DeleteResult
     *
     * @throws HookBridgeException
     */
    public function deleteAPIKey(string $keyId): DeleteResult
    {
        $data = $this->request('DELETE', "/v1/api-keys/{$keyId}")['data'] ?? [];
        return new DeleteResult(deleted: $data['deleted'] ?? true, id: $data['id'] ?? null);
    }

    /**
     * Create a new webhook endpoint.
     *
     * @param string $url HTTPS URL of the webhook endpoint (must be publicly accessible)
     * @param string|null $description Optional description of the endpoint
     * @param bool $hmacEnabled Whether to sign webhooks with HMAC-SHA256 (default: true)
     * @param int|null $rateLimitRps Rate limit in requests per second (0 = no limit)
     * @param int|null $burst Maximum burst size for rate limiting
     * @param array<string, string>|null $headers Custom headers to include in webhook requests
     * @param bool|null $ephemeral Create an auto-expiring endpoint for CI/test workflows
     * @param int|null $ttlMinutes Time-to-live in minutes for ephemeral endpoints (default 30)
     * @param EventSubscriptions|null $subscriptions Which event types the endpoint receives (empty lists mean all events)
     *
     * @return CreateEndpointResponse The created endpoint with signing_secret (shown only once!)
     *
     * @throws HookBridgeException
     */
    public function createEndpoint(
        string $url,
        ?string $description = null,
        bool $hmacEnabled = true,
        ?int $rateLimitRps = null,
        ?int $burst = null,
        ?array $headers = null,
        ?bool $ephemeral = null,
        ?int $ttlMinutes = null,
        ?EventSubscriptions $subscriptions = null,
    ): CreateEndpointResponse {
        $body = [
            'url' => $url,
            'hmac_enabled' => $hmacEnabled,
        ];

        if ($description !== null) {
            $body['description'] = $description;
        }
        if ($rateLimitRps !== null && $rateLimitRps > 0) {
            $body['rate_limit_rps'] = $rateLimitRps;
        }
        if ($burst !== null && $burst > 0) {
            $body['burst'] = $burst;
        }
        if ($headers !== null) {
            $body['headers'] = $this->jsonObject($headers);
        }
        if ($ephemeral !== null) {
            $body['ephemeral'] = $ephemeral;
        }
        if ($ttlMinutes !== null) {
            $body['ttl_minutes'] = $ttlMinutes;
        }
        if ($subscriptions !== null) {
            $body['subscriptions'] = $subscriptions->toArray();
        }

        $response = $this->request('POST', '/v1/endpoints', $body);
        $data = $response['data'];

        return new CreateEndpointResponse(
            id: $data['id'],
            url: $data['url'],
            signingSecret: $data['signing_secret'],
            description: $data['description'] ?? null,
            createdAt: new DateTimeImmutable($data['created_at']),
            ephemeral: $data['ephemeral'] ?? null,
            expiresAt: isset($data['expires_at']) ? new DateTimeImmutable($data['expires_at']) : null,
            subscriptions: $this->parseSubscriptions($data['subscriptions'] ?? null),
            signingKeyId: $data['signing_key_id'] ?? null,
            keyHint: $data['key_hint'] ?? null,
        );
    }

    /**
     * Get details for a specific endpoint.
     *
     * @param string $endpointId The endpoint ID to retrieve
     *
     * @return Endpoint
     *
     * @throws HookBridgeException
     */
    public function getEndpoint(string $endpointId): Endpoint
    {
        $response = $this->request('GET', "/v1/endpoints/{$endpointId}");
        $data = $response['data'];

        return new Endpoint(
            id: $data['id'],
            url: $data['url'],
            description: $data['description'] ?? null,
            hmacEnabled: $data['hmac_enabled'] ?? true,
            rateLimitRps: $data['rate_limit_rps'] ?? null,
            burst: $data['burst'] ?? null,
            headers: $data['headers'] ?? null,
            paused: $data['paused'],
            createdAt: new DateTimeImmutable($data['created_at']),
            updatedAt: new DateTimeImmutable($data['updated_at']),
            ephemeral: $data['ephemeral'] ?? null,
            expiresAt: isset($data['expires_at']) ? new DateTimeImmutable($data['expires_at']) : null,
            subscriptions: $this->parseSubscriptions($data['subscriptions'] ?? null),
        );
    }

    /**
     * List all endpoints for the project.
     *
     * @param int|null $limit Maximum results to return (1-100, default 50)
     * @param string|null $cursor Pagination cursor from previous response
     * @param string|null $eventType Only endpoints that would receive an event of this type
     *
     * @return ListEndpointsResponse
     *
     * @throws HookBridgeException
     */
    public function listEndpoints(?int $limit = null, ?string $cursor = null, ?string $eventType = null): ListEndpointsResponse
    {
        $params = [];

        if ($eventType !== null) {
            $params['event_type'] = $eventType;
        }

        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }

        $path = '/v1/endpoints';
        if (!empty($params)) {
            $path .= '?' . http_build_query($params);
        }

        $response = $this->request('GET', $path);

        return new ListEndpointsResponse(
            endpoints: array_map(
                fn(array $e) => new EndpointSummary(
                    id: $e['id'],
                    url: $e['url'],
                    description: $e['description'] ?? null,
                    paused: $e['paused'],
                    createdAt: new DateTimeImmutable($e['created_at']),
                    ephemeral: $e['ephemeral'] ?? null,
                    expiresAt: isset($e['expires_at']) ? new DateTimeImmutable($e['expires_at']) : null,
                    subscriptions: $this->parseSubscriptions($e['subscriptions'] ?? null),
                ),
                $response['data']
            ),
            hasMore: ($response['meta']['next_cursor'] ?? '') !== '',
            nextCursor: ($response['meta']['next_cursor'] ?? '') !== '' ? $response['meta']['next_cursor'] : null,
        );
    }

    /**
     * Update an existing endpoint.
     *
     * @param string $endpointId The endpoint ID to update
     * @param string|null $url New HTTPS URL (optional)
     * @param string|null $description New description (optional)
     * @param bool|null $hmacEnabled Whether to sign webhooks (optional)
     * @param int|null $rateLimitRps New rate limit (optional)
     * @param int|null $burst New burst size (optional)
     * @param array<string, string>|null $headers New custom headers (optional)
     * @param EventSubscriptions|null $subscriptions Replaces the endpoint's subscriptions (optional, omitted means unchanged)
     *
     * @return UpdateEndpointResponse The endpoint ID, whether it was updated, and its subscriptions when returned
     *
     * @throws HookBridgeException
     */
    public function updateEndpoint(
        string $endpointId,
        ?string $url = null,
        ?string $description = null,
        ?bool $hmacEnabled = null,
        ?int $rateLimitRps = null,
        ?int $burst = null,
        ?array $headers = null,
        ?EventSubscriptions $subscriptions = null,
    ): UpdateEndpointResponse {
        $body = [];

        if ($url !== null) {
            $body['url'] = $url;
        }
        if ($description !== null) {
            $body['description'] = $description;
        }
        if ($hmacEnabled !== null) {
            $body['hmac_enabled'] = $hmacEnabled;
        }
        if ($rateLimitRps !== null) {
            $body['rate_limit_rps'] = $rateLimitRps;
        }
        if ($burst !== null) {
            $body['burst'] = $burst;
        }
        if ($headers !== null) {
            $body['headers'] = $this->jsonObject($headers);
        }
        if ($subscriptions !== null) {
            $body['subscriptions'] = $subscriptions->toArray();
        }

        $response = $this->request('PATCH', "/v1/endpoints/{$endpointId}", $body);
        $data = $response['data'];

        return new UpdateEndpointResponse(
            id: $data['id'],
            updated: $data['updated'],
            subscriptions: $this->parseSubscriptions($data['subscriptions'] ?? null),
        );
    }

    /**
     * Delete an endpoint (soft-delete).
     *
     * The endpoint will no longer accept new messages, but existing messages
     * will continue to be delivered.
     *
     * @param string $endpointId The endpoint ID to delete
     *
     * @return DeleteResult
     *
     * @throws HookBridgeException
     */
    public function deleteEndpoint(string $endpointId): DeleteResult
    {
        $data = $this->request('DELETE', "/v1/endpoints/{$endpointId}")['data'] ?? [];
        return new DeleteResult(deleted: $data['deleted'] ?? true, id: $data['id'] ?? $endpointId);
    }

    /**
     * Check that the API is up. Needs no authentication and sends no API key.
     *
     * @throws HookBridgeException
     */
    public function health(): HealthResponse
    {
        $data = $this->requestWithClient($this->publicClient, 'GET', '/health');

        foreach (['status', 'service', 'version', 'timestamp'] as $field) {
            if (!isset($data[$field]) || !is_string($data[$field])) {
                throw new HookBridgeException("Invalid health response: missing {$field}");
            }
        }

        try {
            $timestamp = new DateTimeImmutable($data['timestamp']);
        } catch (\Exception) {
            throw new HookBridgeException('Invalid health response: bad timestamp');
        }

        return new HealthResponse(
            status: $data['status'],
            service: $data['service'],
            version: $data['version'],
            timestamp: $timestamp,
        );
    }

    public function pauseEndpoint(string $endpointId): PauseState
    {
        $data = $this->request('POST', "/v1/endpoints/{$endpointId}/pause")['data'];
        return new PauseState(id: $data['id'], paused: $data['paused']);
    }

    public function resumeEndpoint(string $endpointId): PauseState
    {
        $data = $this->request('POST', "/v1/endpoints/{$endpointId}/resume")['data'];
        return new PauseState(
            id: $data['id'],
            paused: $data['paused'],
            messagesRequeued: $data['messages_requeued'] ?? null,
        );
    }

    /**
     * Create a new signing key for an endpoint.
     *
     * @param string $endpointId The endpoint ID to create the signing key for
     *
     * @return CreateSigningKeyResponse The new signing_secret (shown only once!)
     *
     * @throws HookBridgeException
     */
    public function createEndpointSigningKey(string $endpointId): CreateSigningKeyResponse
    {
        $response = $this->request('POST', "/v1/endpoints/{$endpointId}/signing-keys");
        $data = $response['data'];

        return new CreateSigningKeyResponse(
            id: $data['id'],
            signingSecret: $data['signing_secret'],
            keyHint: $data['key_hint'] ?? null,
            createdAt: isset($data['created_at']) ? new DateTimeImmutable($data['created_at']) : null,
        );
    }

    public function listEndpointSigningKeys(string $endpointId): array
    {
        $response = $this->request('GET', "/v1/endpoints/{$endpointId}/signing-keys");

        return array_map(fn(array $key) => new SigningKey(
            id: $key['id'],
            keyHint: $key['key_hint'],
            createdAt: new DateTimeImmutable($key['created_at']),
        ), $response['data']);
    }

    public function deleteEndpointSigningKey(string $endpointId, string $keyId): void
    {
        $this->request('DELETE', "/v1/endpoints/{$endpointId}/signing-keys/{$keyId}");
    }

    public function createPullEndpoint(
        ?string $name = null,
        ?string $description = null,
        ?int $retentionDays = null,
        ?string $eventTypeSource = null,
        ?string $eventTypePath = null,
        ?bool $verifyStaticToken = null,
        ?string $tokenHeaderName = null,
        ?string $tokenQueryParam = null,
        ?string $tokenValue = null,
        ?bool $verifyHmac = null,
        ?string $hmacHeaderName = null,
        ?string $hmacSecret = null,
        ?string $timestampHeaderName = null,
        ?int $timestampTtlSeconds = null,
        ?bool $verifyIpAllowlist = null,
        ?array $allowedCidrs = null,
        ?array $idempotencyHeaderNames = null,
        ?int $ingestResponseCode = null,
        ?string $hmacSignatureEncoding = null,
        ?string $hmacSignatureScheme = null,
    ): CreatePullEndpointResponse {
        $body = array_filter([
            'name' => $name,
            'description' => $description,
            'retention_days' => $retentionDays,
            'event_type_source' => $eventTypeSource,
            'event_type_path' => $eventTypePath,
            'verify_static_token' => $verifyStaticToken,
            'token_header_name' => $tokenHeaderName,
            'token_query_param' => $tokenQueryParam,
            'token_value' => $tokenValue,
            'verify_hmac' => $verifyHmac,
            'hmac_header_name' => $hmacHeaderName,
            'hmac_secret' => $hmacSecret,
            'timestamp_header_name' => $timestampHeaderName,
            'timestamp_ttl_seconds' => $timestampTtlSeconds,
            'verify_ip_allowlist' => $verifyIpAllowlist,
            'allowed_cidrs' => $allowedCidrs,
            'idempotency_header_names' => $idempotencyHeaderNames,
            'ingest_response_code' => $ingestResponseCode,
            'hmac_signature_encoding' => $hmacSignatureEncoding,
            'hmac_signature_scheme' => $hmacSignatureScheme,
        ], static fn($value) => $value !== null);

        $data = $this->request('POST', '/v1/pull-endpoints', $body)['data'];
        $endpoint = $this->parsePullEndpoint($data);

        return new CreatePullEndpointResponse(
            id: $endpoint->id,
            mode: $endpoint->mode,
            ingestUrl: $endpoint->ingestUrl,
            active: $endpoint->active,
            paused: $endpoint->paused,
            createdAt: $endpoint->createdAt,
            updatedAt: $endpoint->updatedAt,
            name: $endpoint->name,
            description: $endpoint->description,
            retentionDays: $endpoint->retentionDays,
            eventTypeSource: $endpoint->eventTypeSource,
            eventTypePath: $endpoint->eventTypePath,
            counts: $endpoint->counts,
            verifyStaticToken: $endpoint->verifyStaticToken,
            tokenHeaderName: $endpoint->tokenHeaderName,
            tokenQueryParam: $endpoint->tokenQueryParam,
            verifyHmac: $endpoint->verifyHmac,
            hmacHeaderName: $endpoint->hmacHeaderName,
            timestampHeaderName: $endpoint->timestampHeaderName,
            timestampTtlSeconds: $endpoint->timestampTtlSeconds,
            verifyIpAllowlist: $endpoint->verifyIpAllowlist,
            allowedCidrs: $endpoint->allowedCidrs,
            ingestResponseCode: $endpoint->ingestResponseCode,
            idempotencyHeaderNames: $endpoint->idempotencyHeaderNames,
            secretToken: $data['secret_token'] ?? null,
            hmacSignatureEncoding: $endpoint->hmacSignatureEncoding,
            hmacSignatureScheme: $endpoint->hmacSignatureScheme,
        );
    }

    public function listPullEndpoints(?int $limit = null, ?string $cursor = null): ListPullEndpointsResponse
    {
        $params = [];
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        $path = '/v1/pull-endpoints' . (!empty($params) ? '?' . http_build_query($params) : '');
        $response = $this->request('GET', $path);

        return new ListPullEndpointsResponse(
            endpoints: array_map(
                static fn(array $endpoint) => new PullEndpointSummary(
                    id: $endpoint['id'],
                    active: $endpoint['active'],
                    paused: $endpoint['paused'],
                    ingestUrl: $endpoint['ingest_url'],
                    createdAt: new DateTimeImmutable($endpoint['created_at']),
                    name: $endpoint['name'] ?? null,
                ),
                $response['data']
            ),
            hasMore: !empty($response['meta']['next_cursor']),
            nextCursor: $response['meta']['next_cursor'] ?? null,
        );
    }

    public function getPullEndpoint(string $endpointId): PullEndpoint
    {
        return $this->parsePullEndpoint($this->request('GET', "/v1/pull-endpoints/{$endpointId}")['data']);
    }

    public function updatePullEndpoint(string $endpointId, array $attributes): PullEndpoint
    {
        $data = $this->request('PATCH', "/v1/pull-endpoints/{$endpointId}", $attributes)['data'] ?? [];
        if (!isset($data['ingest_url'], $data['created_at'], $data['updated_at'], $data['active'], $data['paused'])) {
            return $this->getPullEndpoint($endpointId);
        }
        return $this->parsePullEndpoint($data);
    }

    public function deletePullEndpoint(string $endpointId): DeleteResult
    {
        $data = $this->request('DELETE', "/v1/pull-endpoints/{$endpointId}")['data'];
        return new DeleteResult(deleted: $data['deleted'], id: $data['id'] ?? null);
    }

    public function pausePullEndpoint(string $endpointId): PauseState
    {
        $data = $this->request('POST', "/v1/pull-endpoints/{$endpointId}/pause")['data'];
        return new PauseState(id: $data['id'], paused: $data['paused']);
    }

    public function resumePullEndpoint(string $endpointId): PauseState
    {
        $data = $this->request('POST', "/v1/pull-endpoints/{$endpointId}/resume")['data'];
        return new PauseState(id: $data['id'], paused: $data['paused']);
    }

    public function listPullEvents(
        string $endpointId,
        ?string $status = null,
        ?string $eventType = null,
        DateTimeImmutable|string|null $since = null,
        DateTimeImmutable|string|null $before = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): ListPullEventsResponse {
        $params = [];
        if ($status !== null) {
            $params['status'] = $status;
        }
        if ($eventType !== null) {
            $params['event_type'] = $eventType;
        }
        if ($since !== null) {
            $params['since'] = $since instanceof DateTimeImmutable ? $since->format('c') : $since;
        }
        if ($before !== null) {
            $params['before'] = $before instanceof DateTimeImmutable ? $before->format('c') : $before;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        $path = "/v1/pull-endpoints/{$endpointId}/events" . (!empty($params) ? '?' . http_build_query($params) : '');
        $response = $this->request('GET', $path);

        return new ListPullEventsResponse(
            events: array_map(
                static fn(array $event) => new PullEventSummary(
                    id: $event['id'],
                    status: $event['status'],
                    sizeBytes: $event['size_bytes'],
                    receivedAt: new DateTimeImmutable($event['received_at']),
                    eventType: $event['event_type'] ?? null,
                    fetchedAt: isset($event['fetched_at']) ? new DateTimeImmutable($event['fetched_at']) : null,
                    deliveredAt: isset($event['delivered_at']) ? new DateTimeImmutable($event['delivered_at']) : null,
                    timing: isset($event['timing']) ? new PullTimingBreakdown(
                        ingestProcessingMs: $event['timing']['ingest_processing_ms'] ?? null,
                        timeToFetchMs: $event['timing']['time_to_fetch_ms'] ?? null,
                        timeToAckMs: $event['timing']['time_to_ack_ms'] ?? null,
                        totalLifecycleMs: $event['timing']['total_lifecycle_ms'] ?? null,
                    ) : null,
                ),
                $response['data']
            ),
            hasMore: $response['meta']['has_more'] ?? false,
            nextCursor: ($response['meta']['next_cursor'] ?? '') !== '' ? ($response['meta']['next_cursor'] ?? null) : null,
        );
    }

    public function getPullEvent(string $endpointId, string $eventId, bool $preview = false): PullEventDetail
    {
        $path = "/v1/pull-endpoints/{$endpointId}/events/{$eventId}";
        if ($preview) {
            $path .= '?preview=true';
        }
        $data = $this->request('GET', $path)['data'];

        return new PullEventDetail(
            id: $data['id'],
            status: $data['status'],
            contentType: $data['content_type'],
            payload: $data['payload'],
            sizeBytes: $data['size_bytes'],
            receivedAt: new DateTimeImmutable($data['received_at']),
            eventType: $data['event_type'] ?? null,
            headers: $data['headers'] ?? null,
            fetchedAt: isset($data['fetched_at']) ? new DateTimeImmutable($data['fetched_at']) : null,
            deliveredAt: isset($data['delivered_at']) ? new DateTimeImmutable($data['delivered_at']) : null,
            timing: isset($data['timing']) ? new PullTimingBreakdown(
                ingestProcessingMs: $data['timing']['ingest_processing_ms'] ?? null,
                timeToFetchMs: $data['timing']['time_to_fetch_ms'] ?? null,
                timeToAckMs: $data['timing']['time_to_ack_ms'] ?? null,
                totalLifecycleMs: $data['timing']['total_lifecycle_ms'] ?? null,
            ) : null,
            deletedAt: isset($data['deleted_at']) ? new DateTimeImmutable($data['deleted_at']) : null,
            deletedByUserId: $data['deleted_by_user_id'] ?? null,
            deletedByApiKeyId: $data['deleted_by_api_key_id'] ?? null,
        );
    }

    public function ackPullEvents(string $endpointId, array $eventIds): AckPullEventsResponse
    {
        $data = $this->request('POST', "/v1/pull-endpoints/{$endpointId}/events/ack", [
            'event_ids' => $eventIds,
        ])['data'];

        return new AckPullEventsResponse(acknowledged: $data['acknowledged']);
    }

    public function getPullLogs(
        ?string $pullEndpointId = null,
        ?string $status = null,
        ?string $eventType = null,
        DateTimeImmutable|string|null $startTime = null,
        DateTimeImmutable|string|null $endTime = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): PullLogsResponse {
        $params = [];
        if ($pullEndpointId !== null) {
            $params['pull_endpoint_id'] = $pullEndpointId;
        }
        if ($status !== null) {
            $params['status'] = $status;
        }
        if ($eventType !== null) {
            $params['event_type'] = $eventType;
        }
        if ($startTime !== null) {
            $params['start_time'] = $startTime instanceof DateTimeImmutable ? $startTime->format('c') : $startTime;
        }
        if ($endTime !== null) {
            $params['end_time'] = $endTime instanceof DateTimeImmutable ? $endTime->format('c') : $endTime;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        $path = '/v1/pull-logs' . (!empty($params) ? '?' . http_build_query($params) : '');
        $response = $this->request('GET', $path);

        return new PullLogsResponse(
            entries: array_map(
                static fn(array $entry) => new PullLogEntry(
                    eventId: $entry['event_id'],
                    pullEndpointId: $entry['pull_endpoint_id'],
                    status: $entry['status'],
                    sizeBytes: $entry['size_bytes'],
                    receivedAt: new DateTimeImmutable($entry['received_at']),
                    endpointName: $entry['endpoint_name'] ?? null,
                    eventType: $entry['event_type'] ?? null,
                    fetchedAt: isset($entry['fetched_at']) ? new DateTimeImmutable($entry['fetched_at']) : null,
                    deliveredAt: isset($entry['delivered_at']) ? new DateTimeImmutable($entry['delivered_at']) : null,
                    timing: isset($entry['timing']) ? new PullTimingBreakdown(
                        ingestProcessingMs: $entry['timing']['ingest_processing_ms'] ?? null,
                        timeToFetchMs: $entry['timing']['time_to_fetch_ms'] ?? null,
                        timeToAckMs: $entry['timing']['time_to_ack_ms'] ?? null,
                        totalLifecycleMs: $entry['timing']['total_lifecycle_ms'] ?? null,
                    ) : null,
                    deletedAt: isset($entry['deleted_at']) ? new DateTimeImmutable($entry['deleted_at']) : null,
                ),
                $response['data']
            ),
            hasMore: $response['meta']['has_more'] ?? false,
            nextCursor: $response['meta']['next_cursor'] ?? null,
        );
    }

    public function getPullMetrics(string $window = '24h', ?string $pullEndpointId = null): Metrics
    {
        $params = ['window' => $window];
        if ($pullEndpointId !== null) {
            $params['pull_endpoint_id'] = $pullEndpointId;
        }
        $data = $this->request('GET', '/v1/pull-metrics?' . http_build_query($params))['data'];

        return new Metrics(
            window: $data['window'],
            totalMessages: $data['total_messages'],
            succeeded: $data['succeeded'],
            failed: $data['failed'],
            retries: $data['retries'],
            successRate: $data['success_rate'],
            avgLatencyMs: $data['avg_latency_ms'],
            avgDeliveryTimeMs: $data['avg_delivery_time_ms'] ?? null,
            avgQueueWaitMs: $data['avg_queue_wait_ms'] ?? null,
        );
    }

    public function getPullTimeseriesMetrics(string $window = '24h', ?string $pullEndpointId = null): PullTimeSeriesMetrics
    {
        $params = ['window' => $window];
        if ($pullEndpointId !== null) {
            $params['pull_endpoint_id'] = $pullEndpointId;
        }
        $data = $this->request('GET', '/v1/pull-metrics/timeseries?' . http_build_query($params))['data'];

        return new PullTimeSeriesMetrics(
            window: $data['window'],
            buckets: array_map(
                static fn(array $bucket) => new PullTimeSeriesBucket(
                    timestamp: new DateTimeImmutable($bucket['timestamp']),
                    succeeded: $bucket['succeeded'],
                    stored: $bucket['stored'],
                    fetched: $bucket['fetched'],
                    total: $bucket['total'],
                ),
                $data['buckets'] ?? [],
            ),
        );
    }

    public function getSubscription(): Subscription
    {
        $data = $this->request('GET', '/v1/billing/subscription')['data'];
        $limits = $data['limits'];
        $usage = $data['usage'];

        return new Subscription(
            plan: $data['plan'],
            status: $data['status'],
            limits: new SubscriptionLimits(
                plan: $limits['plan'],
                messagesPerMonth: $limits['messages_per_month'],
                maxProjects: $limits['max_projects'],
                maxEndpoints: $limits['max_endpoints'],
                retentionDays: $limits['retention_days'],
                maxRetries: $limits['max_retries'] ?? null,
                overageRatePerMessage: $limits['overage_rate_per_message'] ?? null,
            ),
            usage: new SubscriptionUsage(
                messagesUsed: $usage['messages_used'],
                periodStart: new DateTimeImmutable($usage['period_start']),
                periodEnd: new DateTimeImmutable($usage['period_end']),
                overageCount: $usage['overage_count'] ?? null,
                overageRate: $usage['overage_rate'] ?? null,
                estimatedOverageCharge: $usage['estimated_overage_charge'] ?? null,
            ),
            cancelAtPeriodEnd: $data['cancel_at_period_end'] ?? null,
            currentPeriodEnd: isset($data['current_period_end'])
                ? new DateTimeImmutable($data['current_period_end'])
                : null,
        );
    }

    public function getUsageHistory(int $limit = 12, int $offset = 0): UsageHistoryResponse
    {
        $response = $this->request('GET', '/v1/billing/usage-history?' . http_build_query(['limit' => $limit, 'offset' => $offset]));

        return new UsageHistoryResponse(
            rows: array_map(
                static fn(array $row) => new \HookBridge\Response\UsageHistoryRow(
                    periodStart: $row['period_start'],
                    periodEnd: $row['period_end'],
                    messageCount: $row['message_count'],
                    overageCount: $row['overage_count'],
                    planLimit: $row['plan_limit'] ?? null,
                ),
                $response['data']
            ),
            total: $response['meta']['total'],
            limit: $response['meta']['limit'],
            offset: $response['meta']['offset'],
            hasMore: $response['meta']['has_more'],
        );
    }

    public function getInvoices(int $limit = 12, ?string $startingAfter = null): InvoicesResponse
    {
        $params = ['limit' => $limit];
        if ($startingAfter !== null) {
            $params['starting_after'] = $startingAfter;
        }
        $response = $this->request('GET', '/v1/billing/invoices?' . http_build_query($params));

        return new InvoicesResponse(
            invoices: array_map(
                static fn(array $invoice) => new \HookBridge\Response\Invoice(
                    id: $invoice['id'],
                    status: $invoice['status'],
                    amountDue: $invoice['amount_due'],
                    amountPaid: $invoice['amount_paid'],
                    currency: $invoice['currency'],
                    periodStart: new DateTimeImmutable($invoice['period_start']),
                    periodEnd: new DateTimeImmutable($invoice['period_end']),
                    created: new DateTimeImmutable($invoice['created']),
                    lines: array_map(
                        static fn(array $line) => new \HookBridge\Response\InvoiceLine(
                            description: $line['description'],
                            amount: $line['amount'],
                            quantity: $line['quantity'],
                        ),
                        $invoice['lines'] ?? [],
                    ),
                    invoicePdf: $invoice['invoice_pdf'] ?? null,
                    hostedInvoiceUrl: $invoice['hosted_invoice_url'] ?? null,
                ),
                $response['data']
            ),
            hasMore: $response['meta']['has_more'],
        );
    }

    public function createInboundEndpoint(
        ?string $url = null,
        ?string $name = null,
        ?string $description = null,
        ?string $mode = null,
        ?bool $verifyStaticToken = null,
        ?string $tokenHeaderName = null,
        ?string $tokenQueryParam = null,
        ?string $tokenValue = null,
        ?bool $verifyHmac = null,
        ?string $hmacHeaderName = null,
        ?string $hmacSecret = null,
        ?string $timestampHeaderName = null,
        ?int $timestampTtlSeconds = null,
        ?bool $verifyIpAllowlist = null,
        ?array $allowedCidrs = null,
        ?array $idempotencyHeaderNames = null,
        ?int $ingestResponseCode = null,
        ?bool $signingEnabled = null,
        ?bool $ephemeral = null,
        ?int $ttlMinutes = null,
        ?string $hmacSignatureEncoding = null,
        ?string $hmacSignatureScheme = null,
    ): InboundEndpointCreatedResponse {
        $body = array_filter([
            'url' => $url,
            'name' => $name,
            'description' => $description,
            'mode' => $mode,
            'verify_static_token' => $verifyStaticToken,
            'token_header_name' => $tokenHeaderName,
            'token_query_param' => $tokenQueryParam,
            'token_value' => $tokenValue,
            'verify_hmac' => $verifyHmac,
            'hmac_header_name' => $hmacHeaderName,
            'hmac_secret' => $hmacSecret,
            'timestamp_header_name' => $timestampHeaderName,
            'timestamp_ttl_seconds' => $timestampTtlSeconds,
            'verify_ip_allowlist' => $verifyIpAllowlist,
            'allowed_cidrs' => $allowedCidrs,
            'idempotency_header_names' => $idempotencyHeaderNames,
            'ingest_response_code' => $ingestResponseCode,
            'signing_enabled' => $signingEnabled,
            'ephemeral' => $ephemeral,
            'ttl_minutes' => $ttlMinutes,
            'hmac_signature_encoding' => $hmacSignatureEncoding,
            'hmac_signature_scheme' => $hmacSignatureScheme,
        ], static fn($value) => $value !== null);

        $data = $this->request('POST', '/v1/inbound-endpoints', $body)['data'];

        return new InboundEndpointCreatedResponse(
            id: $data['id'],
            name: $data['name'] ?? '',
            url: $data['url'] ?? '',
            mode: $data['mode'] ?? 'forward',
            ingestUrl: $data['ingest_url'],
            secretToken: $data['secret_token'],
            createdAt: new DateTimeImmutable($data['created_at']),
            signingKeyId: $data['signing_key_id'] ?? null,
            signingSecret: $data['signing_secret'] ?? null,
            keyHint: $data['key_hint'] ?? null,
            ephemeral: $data['ephemeral'] ?? null,
            expiresAt: isset($data['expires_at']) ? new DateTimeImmutable($data['expires_at']) : null,
            hmacSignatureEncoding: $data['hmac_signature_encoding'] ?? null,
            hmacSignatureScheme: $data['hmac_signature_scheme'] ?? null,
        );
    }

    public function listInboundEndpoints(?int $limit = null, ?string $cursor = null): ListInboundEndpointsResponse
    {
        $params = [];
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        $path = '/v1/inbound-endpoints' . (!empty($params) ? '?' . http_build_query($params) : '');
        $response = $this->request('GET', $path);

        return new ListInboundEndpointsResponse(
            endpoints: array_map(
                static fn(array $endpoint) => new InboundEndpointSummary(
                    id: $endpoint['id'],
                    name: $endpoint['name'],
                    url: $endpoint['url'] ?? '',
                    mode: $endpoint['mode'] ?? 'forward',
                    active: $endpoint['active'],
                    paused: $endpoint['paused'],
                    createdAt: new DateTimeImmutable($endpoint['created_at']),
                    ephemeral: $endpoint['ephemeral'] ?? null,
                    expiresAt: isset($endpoint['expires_at']) ? new DateTimeImmutable($endpoint['expires_at']) : null,
                ),
                $response['data']
            ),
            hasMore: ($response['meta']['next_cursor'] ?? '') !== '',
            nextCursor: ($response['meta']['next_cursor'] ?? '') !== '' ? $response['meta']['next_cursor'] : null,
        );
    }

    public function getInboundEndpoint(string $endpointId): InboundEndpoint
    {
        $data = $this->request('GET', "/v1/inbound-endpoints/{$endpointId}")['data'];

        return new InboundEndpoint(
            id: $data['id'],
            name: $data['name'],
            url: $data['url'] ?? '',
            mode: $data['mode'] ?? 'forward',
            active: $data['active'],
            paused: $data['paused'],
            verifyStaticToken: $data['verify_static_token'],
            verifyHmac: $data['verify_hmac'],
            verifyIpAllowlist: $data['verify_ip_allowlist'],
            ingestResponseCode: $data['ingest_response_code'],
            idempotencyHeaderNames: $data['idempotency_header_names'] ?? [],
            signingEnabled: $data['signing_enabled'],
            createdAt: new DateTimeImmutable($data['created_at']),
            updatedAt: new DateTimeImmutable($data['updated_at']),
            description: $data['description'] ?? null,
            ephemeral: $data['ephemeral'] ?? null,
            expiresAt: isset($data['expires_at']) ? new DateTimeImmutable($data['expires_at']) : null,
            hmacSignatureEncoding: $data['hmac_signature_encoding'] ?? null,
            hmacSignatureScheme: $data['hmac_signature_scheme'] ?? null,
            ingestUrl: $data['ingest_url'] ?? null,
        );
    }

    public function updateInboundEndpoint(string $endpointId, array $attributes): UpdateResult
    {
        $data = $this->request('PATCH', "/v1/inbound-endpoints/{$endpointId}", $attributes)['data'];
        return new UpdateResult(id: $data['id'], updated: $data['updated']);
    }

    public function deleteInboundEndpoint(string $endpointId): DeleteResult
    {
        $data = $this->request('DELETE', "/v1/inbound-endpoints/{$endpointId}")['data'];
        return new DeleteResult(deleted: $data['deleted'], id: $data['id'] ?? null);
    }

    public function pauseInboundEndpoint(string $endpointId): PauseState
    {
        $data = $this->request('POST', "/v1/inbound-endpoints/{$endpointId}/pause")['data'];
        return new PauseState(id: $data['id'], paused: $data['paused']);
    }

    public function resumeInboundEndpoint(string $endpointId): PauseState
    {
        $data = $this->request('POST', "/v1/inbound-endpoints/{$endpointId}/resume")['data'];
        return new PauseState(id: $data['id'], paused: $data['paused']);
    }

    public function createInboundSigningKey(string $endpointId): CreateSigningKeyResponse
    {
        $response = $this->request('POST', "/v1/inbound-endpoints/{$endpointId}/signing-keys");
        $data = $response['data'];
        return new CreateSigningKeyResponse(
            id: $data['id'],
            signingSecret: $data['signing_secret'],
            keyHint: $data['key_hint'] ?? null,
            createdAt: isset($data['created_at']) ? new DateTimeImmutable($data['created_at']) : null,
        );
    }

    public function listInboundSigningKeys(string $endpointId): array
    {
        $response = $this->request('GET', "/v1/inbound-endpoints/{$endpointId}/signing-keys");
        return array_map(
            fn(array $key) => new SigningKey(
                id: $key['id'],
                keyHint: $key['key_hint'],
                createdAt: new DateTimeImmutable($key['created_at']),
            ),
            $response['data']
        );
    }

    public function deleteInboundSigningKey(string $endpointId, string $keyId): void
    {
        $this->request('DELETE', "/v1/inbound-endpoints/{$endpointId}/signing-keys/{$keyId}");
    }

    public function listenInboundEndpoint(string $endpointId, ?string $after = null): ListenInboundEndpointResponse
    {
        $params = [];
        if ($after !== null) {
            $params['after'] = $after;
        }
        $path = "/v1/inbound-endpoints/{$endpointId}/listen" . (!empty($params) ? '?' . http_build_query($params) : '');
        $response = $this->request('GET', $path);

        return new ListenInboundEndpointResponse(
            messages: array_map(
                static fn(array $msg) => new ListenMessage(
                    messageId: $msg['message_id'],
                    contentType: $msg['content_type'],
                    headers: $msg['headers'],
                    sizeBytes: $msg['size_bytes'],
                    receivedAt: new DateTimeImmutable($msg['received_at']),
                    body: $msg['body'] ?? null,
                    bodyEncoding: $msg['body_encoding'] ?? null,
                    bodyError: $msg['body_error'] ?? null,
                ),
                $response['data']
            ),
            nextCursor: $response['meta']['next_cursor'] ?? null,
        );
    }

    public function replayInboundMessage(string $messageId, ?string $clientName = null): SendResponse
    {
        $response = $this->request('POST', "/v1/inbound-messages/{$messageId}/replay", null, $this->clientNameHeaders($clientName));
        $data = $response['data'];
        return new SendResponse(messageId: $data['message_id'], status: $data['status'], message: $response['message'] ?? null);
    }

    public function getInboundMessage(string $messageId): InboundMessage
    {
        return $this->parseInboundMessage($this->request('GET', "/v1/inbound-messages/{$messageId}")['data']);
    }

    public function getInboundMessageAttempts(string $messageId): AttemptsResponse
    {
        $response = $this->request('GET', "/v1/inbound-messages/{$messageId}/attempts");

        return new AttemptsResponse(
            attempts: array_map(fn(array $attempt) => $this->parseAttemptRecord($attempt), $response['data']),
            hasMore: $response['meta']['has_more'],
        );
    }

    public function replayAllInboundMessages(string $status, ?string $inboundEndpointId = null, ?int $limit = null, ?string $clientName = null): ReplayAllMessagesResponse
    {
        $params = ['status' => $status];
        if ($inboundEndpointId !== null) {
            $params['inbound_endpoint_id'] = $inboundEndpointId;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        $response = $this->request('POST', '/v1/inbound-messages/replay-all?' . http_build_query($params), null, $this->clientNameHeaders($clientName));
        $data = $response['data'];

        return new ReplayAllMessagesResponse(
            replayed: $data['replayed'],
            failed: $data['failed'],
            stuck: $data['stuck'],
            replayedMessageIds: $data['replayed_message_ids'] ?? [],
            stuckMessageIds: $data['stuck_message_ids'] ?? [],
            message: $response['message'] ?? null,
        );
    }

    public function replayAllInboundMessagesDryRun(string $status, ?string $inboundEndpointId = null, ?int $limit = null): ReplayAllDryRunResponse
    {
        $params = ['status' => $status];
        if ($inboundEndpointId !== null) {
            $params['inbound_endpoint_id'] = $inboundEndpointId;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        $params['dry_run'] = 'true';

        $data = $this->request('POST', '/v1/inbound-messages/replay-all?' . http_build_query($params))['data'];

        return new ReplayAllDryRunResponse(wouldReplay: $data['would_replay']);
    }

    public function listInboundMessageActions(string $messageId, ?string $cursor = null, ?int $limit = null): ListMessageActionsResponse
    {
        return $this->fetchMessageActions('/v1/inbound-messages/' . rawurlencode($messageId) . '/actions', $cursor, $limit);
    }

    public function replayBatchInboundMessages(array $messageIds, ?string $clientName = null): ReplayBatchMessagesResponse
    {
        $response = $this->request('POST', '/v1/inbound-messages/replay-batch', ['message_ids' => $messageIds], $this->clientNameHeaders($clientName));
        $data = $response['data'];

        return new ReplayBatchMessagesResponse(
            replayed: $data['replayed'],
            failed: $data['failed'],
            stuck: $data['stuck'],
            results: array_map(
                static fn(array $result) => new \HookBridge\Response\ReplayBatchResult(
                    messageId: $result['message_id'],
                    status: $result['status'],
                    error: $result['error'] ?? null,
                    errorCode: $result['error_code'] ?? null,
                ),
                $data['results'] ?? [],
            ),
            message: $response['message'] ?? null,
        );
    }

    public function getInboundLogs(?string $status = null, ?string $inboundEndpointId = null, DateTimeImmutable|string|null $startTime = null, DateTimeImmutable|string|null $endTime = null, ?int $limit = null, ?string $cursor = null): InboundLogsResponse
    {
        $params = [];
        if ($status !== null) {
            $params['status'] = $status;
        }
        if ($inboundEndpointId !== null) {
            $params['inbound_endpoint_id'] = $inboundEndpointId;
        }
        if ($startTime !== null) {
            $params['start_time'] = $startTime instanceof DateTimeImmutable ? $startTime->format('c') : $startTime;
        }
        if ($endTime !== null) {
            $params['end_time'] = $endTime instanceof DateTimeImmutable ? $endTime->format('c') : $endTime;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        $response = $this->request('GET', '/v1/inbound-logs' . (!empty($params) ? '?' . http_build_query($params) : ''));

        return new InboundLogsResponse(
            entries: array_map(
                static fn(array $entry) => new \HookBridge\Response\InboundLogEntry(
                    messageId: $entry['message_id'],
                    inboundEndpointId: $entry['inbound_endpoint_id'],
                    endpoint: $entry['endpoint'],
                    status: $entry['status'],
                    attemptCount: $entry['attempt_count'],
                    receivedAt: new DateTimeImmutable($entry['received_at']),
                    deliveredAt: isset($entry['delivered_at']) ? new DateTimeImmutable($entry['delivered_at']) : null,
                    responseStatus: $entry['response_status'] ?? null,
                    responseLatencyMs: $entry['response_latency_ms'] ?? null,
                    lastError: $entry['last_error'] ?? null,
                    totalDeliveryMs: $entry['total_delivery_ms'] ?? null,
                    deletedAt: isset($entry['deleted_at']) ? new DateTimeImmutable($entry['deleted_at']) : null,
                ),
                $response['data']
            ),
            hasMore: $response['meta']['has_more'],
            nextCursor: $response['meta']['next_cursor'] ?? null,
        );
    }

    public function getInboundMetrics(string $window = '24h', ?string $inboundEndpointId = null): InboundMetrics
    {
        $params = ['window' => $window];
        if ($inboundEndpointId !== null) {
            $params['inbound_endpoint_id'] = $inboundEndpointId;
        }
        $data = $this->request('GET', '/v1/inbound-metrics?' . http_build_query($params))['data'];

        return new InboundMetrics(
            window: $data['window'],
            totalMessages: $data['total_messages'],
            succeeded: $data['succeeded'],
            failed: $data['failed'],
            retries: $data['retries'],
            successRate: $data['success_rate'],
            avgLatencyMs: $data['avg_latency_ms'],
            avgDeliveryTimeMs: $data['avg_delivery_time_ms'],
            avgQueueWaitMs: $data['avg_queue_wait_ms'] ?? null,
        );
    }

    public function getInboundTimeseriesMetrics(string $window = '24h', ?string $inboundEndpointId = null): TimeSeriesMetrics
    {
        $params = ['window' => $window];
        if ($inboundEndpointId !== null) {
            $params['inbound_endpoint_id'] = $inboundEndpointId;
        }
        $data = $this->request('GET', '/v1/inbound-metrics/timeseries?' . http_build_query($params))['data'];

        return new TimeSeriesMetrics(
            window: $data['window'],
            buckets: array_map(
                static fn(array $bucket) => new TimeSeriesBucket(
                    timestamp: new DateTimeImmutable($bucket['timestamp']),
                    succeeded: $bucket['succeeded'],
                    failed: $bucket['failed'],
                    retrying: $bucket['retrying'],
                    total: $bucket['total'],
                    avgLatencyMs: $bucket['avg_latency_ms'],
                ),
                $data['buckets'] ?? []
            ),
        );
    }

    public function listInboundRejections(?string $inboundEndpointId = null, DateTimeImmutable|string|null $startTime = null, DateTimeImmutable|string|null $endTime = null, ?int $limit = null, ?string $cursor = null): InboundRejectionsResponse
    {
        $params = [];
        if ($inboundEndpointId !== null) {
            $params['inbound_endpoint_id'] = $inboundEndpointId;
        }
        if ($startTime !== null) {
            $params['start_time'] = $startTime instanceof DateTimeImmutable ? $startTime->format('c') : $startTime;
        }
        if ($endTime !== null) {
            $params['end_time'] = $endTime instanceof DateTimeImmutable ? $endTime->format('c') : $endTime;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        $response = $this->request('GET', '/v1/inbound-rejections' . (!empty($params) ? '?' . http_build_query($params) : ''));

        return new InboundRejectionsResponse(
            entries: array_map(
                static fn(array $entry) => new InboundRejection(
                    id: $entry['id'],
                    reasonCode: $entry['reason_code'],
                    receivedAt: new DateTimeImmutable($entry['received_at']),
                    inboundEndpointId: $entry['inbound_endpoint_id'] ?? null,
                    reasonDetail: $entry['reason_detail'] ?? null,
                    sourceIp: $entry['source_ip'] ?? null,
                    headersRedacted: $entry['headers_redacted'] ?? null,
                ),
                $response['data']
            ),
            hasMore: $response['meta']['has_more'],
            nextCursor: $response['meta']['next_cursor'] ?? null,
        );
    }

    public function createExport(string|DateTimeImmutable $startTime, string|DateTimeImmutable $endTime, ?string $status = null, ?string $endpointId = null, ?string $direction = null, ?string $inboundEndpointId = null): ExportRecord
    {
        $body = [
            'start_time' => $startTime instanceof DateTimeImmutable ? $startTime->format('c') : $startTime,
            'end_time' => $endTime instanceof DateTimeImmutable ? $endTime->format('c') : $endTime,
        ];
        if ($status !== null) {
            $body['status'] = $status;
        }
        if ($endpointId !== null) {
            $body['endpoint_id'] = $endpointId;
        }
        if ($direction !== null) {
            $body['direction'] = $direction;
        }
        if ($inboundEndpointId !== null) {
            $body['inbound_endpoint_id'] = $inboundEndpointId;
        }
        return $this->parseExportRecord($this->request('POST', '/v1/exports', $body)['data']);
    }

    public function listExports(): array
    {
        $response = $this->request('GET', '/v1/exports');
        return array_map(fn(array $export) => $this->parseExportRecord($export), $response['data']);
    }

    public function getExport(string $exportId): ExportRecord
    {
        return $this->parseExportRecord($this->request('GET', "/v1/exports/{$exportId}")['data']);
    }

    public function deleteExport(string $exportId): void
    {
        $this->request('DELETE', "/v1/exports/{$exportId}");
    }

    public function deleteMessage(string $messageId): DeleteMessageResult
    {
        $data = $this->request('DELETE', "/v1/messages/{$messageId}")['data'];
        return new DeleteMessageResult(
            messageId: $data['message_id'],
            deletedAt: new DateTimeImmutable($data['deleted_at']),
            alreadyDeleted: $data['already_deleted'],
        );
    }

    /** @param list<string> $messageIds */
    public function deleteMessagesBatch(array $messageIds): DeleteBatchResult
    {
        $data = $this->request('POST', '/v1/messages/delete-batch', ['message_ids' => $messageIds])['data'];
        return $this->parseDeleteBatch($data);
    }

    public function deleteMessagesAll(
        ?string $status = null,
        ?string $endpointId = null,
        DateTimeImmutable|string|null $createdAfter = null,
        DateTimeImmutable|string|null $createdBefore = null,
        ?int $limit = null,
    ): DeleteAllResult {
        $query = [];
        if ($status !== null) {
            $query['status'] = $status;
        }
        if ($endpointId !== null) {
            $query['endpoint_id'] = $endpointId;
        }
        if ($createdAfter !== null) {
            $query['created_after'] = $createdAfter instanceof DateTimeImmutable ? $createdAfter->format('c') : $createdAfter;
        }
        if ($createdBefore !== null) {
            $query['created_before'] = $createdBefore instanceof DateTimeImmutable ? $createdBefore->format('c') : $createdBefore;
        }
        if ($limit !== null) {
            $query['limit'] = (string) $limit;
        }
        $path = '/v1/messages/delete-all' . ($query ? '?' . http_build_query($query) : '');
        return $this->parseDeleteAll($this->request('POST', $path));
    }

    public function deleteInboundMessage(string $messageId): DeleteMessageResult
    {
        $data = $this->request('DELETE', "/v1/inbound-messages/{$messageId}")['data'];
        return new DeleteMessageResult(
            messageId: $data['message_id'],
            deletedAt: new DateTimeImmutable($data['deleted_at']),
            alreadyDeleted: $data['already_deleted'],
        );
    }

    /** @param list<string> $messageIds */
    public function deleteInboundMessagesBatch(array $messageIds): DeleteBatchResult
    {
        $data = $this->request('POST', '/v1/inbound-messages/delete-batch', ['message_ids' => $messageIds])['data'];
        return $this->parseDeleteBatch($data);
    }

    public function deleteInboundMessagesAll(
        ?string $status = null,
        ?string $inboundEndpointId = null,
        DateTimeImmutable|string|null $receivedAfter = null,
        DateTimeImmutable|string|null $receivedBefore = null,
        ?int $limit = null,
    ): DeleteAllResult {
        $query = [];
        if ($status !== null) {
            $query['status'] = $status;
        }
        if ($inboundEndpointId !== null) {
            $query['inbound_endpoint_id'] = $inboundEndpointId;
        }
        if ($receivedAfter !== null) {
            $query['received_after'] = $receivedAfter instanceof DateTimeImmutable ? $receivedAfter->format('c') : $receivedAfter;
        }
        if ($receivedBefore !== null) {
            $query['received_before'] = $receivedBefore instanceof DateTimeImmutable ? $receivedBefore->format('c') : $receivedBefore;
        }
        if ($limit !== null) {
            $query['limit'] = (string) $limit;
        }
        $path = '/v1/inbound-messages/delete-all' . ($query ? '?' . http_build_query($query) : '');
        return $this->parseDeleteAll($this->request('POST', $path));
    }

    public function deletePullEvent(string $endpointId, string $eventId): DeleteEventResult
    {
        $data = $this->request('DELETE', "/v1/pull-endpoints/{$endpointId}/events/{$eventId}")['data'];
        return new DeleteEventResult(
            eventId: $data['event_id'],
            deletedAt: new DateTimeImmutable($data['deleted_at']),
            alreadyDeleted: $data['already_deleted'],
        );
    }

    /** @param list<string> $eventIds */
    public function deletePullEventsBatch(string $endpointId, array $eventIds): DeleteEventBatchResult
    {
        $data = $this->request(
            'POST',
            "/v1/pull-endpoints/{$endpointId}/events/delete-batch",
            ['message_ids' => $eventIds]
        )['data'];
        return new DeleteEventBatchResult(
            results: array_map(
                fn(array $item) => new DeleteEventBatchItemResult(
                    eventId: $item['event_id'],
                    outcome: $item['outcome'],
                    deletedAt: isset($item['deleted_at']) ? new DateTimeImmutable($item['deleted_at']) : null,
                ),
                $data['results']
            ),
            deletedCount: $data['deleted_count'],
            alreadyDeletedCount: $data['already_deleted_count'],
            notFoundCount: $data['not_found_count'],
        );
    }

    public function deletePullEventsAll(
        string $endpointId,
        ?string $status = null,
        ?string $eventType = null,
        DateTimeImmutable|string|null $receivedAfter = null,
        DateTimeImmutable|string|null $receivedBefore = null,
        ?int $limit = null,
    ): DeletePullEventsAllResult {
        $query = [];
        if ($status !== null) {
            $query['status'] = $status;
        }
        if ($eventType !== null) {
            $query['event_type'] = $eventType;
        }
        if ($receivedAfter !== null) {
            $query['received_after'] = $receivedAfter instanceof DateTimeImmutable ? $receivedAfter->format('c') : $receivedAfter;
        }
        if ($receivedBefore !== null) {
            $query['received_before'] = $receivedBefore instanceof DateTimeImmutable ? $receivedBefore->format('c') : $receivedBefore;
        }
        if ($limit !== null) {
            $query['limit'] = (string) $limit;
        }
        $path = "/v1/pull-endpoints/{$endpointId}/events/delete-all" . ($query ? '?' . http_build_query($query) : '');
        $response = $this->request('POST', $path);
        $data = $response['data'];
        $error = $response['error'] ?? null;
        return new DeletePullEventsAllResult(
            deleted: $data['deleted'],
            deletedEventIds: $data['deleted_event_ids'] ?? [],
            error: $error ? new DeletePartialError(code: $error['code'], message: $error['message']) : null,
        );
    }

    /**
     * @param list<string>|null $userIds
     * @param list<string>|null $apiKeyIds
     */
    public function lookupActors(?array $userIds = null, ?array $apiKeyIds = null): ActorLookupResult
    {
        $query = [];
        if ($userIds !== null && count($userIds) > 0) {
            $query['user_id'] = implode(',', $userIds);
        }
        if ($apiKeyIds !== null && count($apiKeyIds) > 0) {
            $query['api_key_id'] = implode(',', $apiKeyIds);
        }
        $path = '/v1/actors/lookup' . ($query ? '?' . http_build_query($query) : '');
        $data = $this->request('GET', $path)['data'];
        return new ActorLookupResult(
            users: $data['users'] ?? null,
            apiKeys: $data['api_keys'] ?? null,
        );
    }

    /** @param array<string, mixed> $data */
    private function parseDeleteBatch(array $data): DeleteBatchResult
    {
        return new DeleteBatchResult(
            results: array_map(
                fn(array $item) => new DeleteBatchItemResult(
                    messageId: $item['message_id'],
                    outcome: $item['outcome'],
                    deletedAt: isset($item['deleted_at']) ? new DateTimeImmutable($item['deleted_at']) : null,
                ),
                $data['results']
            ),
            deletedCount: $data['deleted_count'],
            alreadyDeletedCount: $data['already_deleted_count'],
            notFoundCount: $data['not_found_count'],
        );
    }

    /** @param array<string, mixed> $response */
    private function parseDeleteAll(array $response): DeleteAllResult
    {
        $data = $response['data'];
        $error = $response['error'] ?? null;
        return new DeleteAllResult(
            deleted: $data['deleted'],
            deletedMessageIds: $data['deleted_message_ids'] ?? [],
            error: $error ? new DeletePartialError(code: $error['code'], message: $error['message']) : null,
        );
    }

    public function downloadExport(string $exportId): string
    {
        return $this->requestWithClient($this->client, 'GET', "/v1/exports/{$exportId}/download", null, true)['location'];
    }

    /**
     * Make an HTTP request to the management API with retries.
     *
     * @param string $method HTTP method
     * @param string $path Request path
     * @param array<string, mixed>|null $body Request body
     *
     * @return array<string, mixed>
     *
     * @throws HookBridgeException
     */
    private function request(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        return $this->requestWithClient($this->client, $method, $path, $body, false, $headers);
    }

    /**
     * Make an HTTP request to the send API with retries.
     *
     * @param string $method HTTP method
     * @param string $path Request path
     * @param array<string, mixed>|null $body Request body
     *
     * @return array<string, mixed>
     *
     * @throws HookBridgeException
     */
    private function requestSend(string $method, string $path, ?array $body = null): array
    {
        return $this->requestWithClient($this->sendClient, $method, $path, $body);
    }

    /**
     * Make an HTTP request with retries using the specified client.
     *
     * @param Client $httpClient The Guzzle client to use
     * @param string $method HTTP method
     * @param string $path Request path
     * @param array<string, mixed>|null $body Request body
     *
     * @return array<string, mixed>
     *
     * @throws HookBridgeException
     */
    private function requestWithClient(Client $httpClient, string $method, string $path, ?array $body = null, bool $allowRedirect = false, array $headers = []): array
    {
        $lastException = null;

        for ($attempt = 0; $attempt <= $this->retries; $attempt++) {
            try {
                $options = ['allow_redirects' => !$allowRedirect];
                if ($headers !== []) {
                    $options['headers'] = $headers;
                }
                if ($body !== null) {
                    $options['json'] = $body;
                }

                $response = $httpClient->request($method, $path, $options);
                if ($allowRedirect && $response->getStatusCode() >= 300 && $response->getStatusCode() < 400) {
                    return ['location' => $response->getHeaderLine('Location')];
                }
                $content = $response->getBody()->getContents();

                if (empty($content)) {
                    return [];
                }

                return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            } catch (RequestException $e) {
                $response = $e->getResponse();

                if ($response !== null) {
                    $statusCode = $response->getStatusCode();

                    // Don't retry client errors (4xx)
                    if ($statusCode >= 400 && $statusCode < 500) {
                        $this->handleErrorResponse($response);
                    }
                }

                $lastException = new HookBridgeException($e->getMessage());
            } catch (ConnectException $e) {
                $lastException = new HookBridgeException("Network error: {$e->getMessage()}");
            }

            // Wait before retrying
            if ($attempt < $this->retries) {
                usleep((int) (pow(2, $attempt) * 100000)); // 100ms, 200ms, 400ms...
            }
        }

        throw $lastException ?? new HookBridgeException('Request failed');
    }

    private function eventTypePath(string $name): string
    {
        return '/v1/event-types/' . rawurlencode($name);
    }

    /**
     * @param array<string, string> $params
     */
    private function queryString(array $params): string
    {
        return $params === [] ? '' : '?' . http_build_query($params);
    }

    private function formatTime(DateTimeImmutable|string $time): string
    {
        return $time instanceof DateTimeImmutable ? $time->format('c') : $time;
    }

    private function jsonObject(mixed $value): mixed
    {
        return $value === [] ? new \stdClass() : $value;
    }

    private function parseSubscriptions(?array $data): ?EventSubscriptions
    {
        if ($data === null) {
            return null;
        }

        return new EventSubscriptions(
            eventTypes: $data['event_types'] ?? [],
            groups: $data['groups'] ?? [],
        );
    }

    private function parseEventType(array $data): EventType
    {
        return new EventType(
            id: $data['id'],
            name: $data['name'],
            description: $data['description'] ?? null,
            group: $data['group'] ?? null,
            schema: $data['schema'] ?? null,
            samplePayload: $data['sample_payload'] ?? null,
            deprecated: $data['deprecated'],
            public: $data['public'],
            autoCreated: $data['auto_created'],
            archivedAt: isset($data['archived_at']) ? new DateTimeImmutable($data['archived_at']) : null,
            createdAt: new DateTimeImmutable($data['created_at']),
            updatedAt: new DateTimeImmutable($data['updated_at']),
        );
    }

    private function parseEvent(array $data): Event
    {
        return new Event(
            id: $data['id'],
            projectId: $data['project_id'],
            eventType: $data['event_type'],
            payloadSha256: $data['payload_sha256'],
            contentType: $data['content_type'],
            sizeBytes: $data['size_bytes'],
            fanoutStatus: $data['fanout_status'],
            matchedCount: $data['matched_count'],
            createdAt: new DateTimeImmutable($data['created_at']),
            payloadAvailable: $data['payload_available'],
            headers: $data['headers'] ?? null,
            idempotencyKey: $data['idempotency_key'] ?? null,
            retentionHours: $data['retention_hours'] ?? null,
            targetEndpointId: $data['target_endpoint_id'] ?? null,
            fannedOutAt: isset($data['fanned_out_at']) ? new DateTimeImmutable($data['fanned_out_at']) : null,
            deletedAt: isset($data['deleted_at']) ? new DateTimeImmutable($data['deleted_at']) : null,
            statusCounts: $data['status_counts'] ?? [],
        );
    }

    private function fetchMessageActions(string $path, ?string $cursor, ?int $limit): ListMessageActionsResponse
    {
        $params = [];
        if ($cursor !== null) {
            $params['cursor'] = $cursor;
        }
        if ($limit !== null) {
            $params['limit'] = (string) $limit;
        }
        if ($params !== []) {
            $path .= '?' . http_build_query($params);
        }

        $response = $this->request('GET', $path);

        return new ListMessageActionsResponse(
            actions: array_map(
                static fn(array $action) => new MessageAction(
                    id: $action['id'],
                    action: $action['action'],
                    userId: $action['user_id'] ?? null,
                    apiKeyId: $action['api_key_id'] ?? null,
                    via: $action['via'],
                    clientName: $action['client_name'] ?? null,
                    createdAt: new DateTimeImmutable($action['created_at']),
                ),
                $response['data'] ?? [],
            ),
            hasMore: $response['meta']['has_more'] ?? false,
            nextCursor: $response['meta']['next_cursor'] ?? null,
        );
    }

    private function parseExportRecord(array $data): ExportRecord
    {
        return new ExportRecord(
            id: $data['id'],
            projectId: $data['project_id'],
            status: $data['status'],
            filterStartTime: new DateTimeImmutable($data['filter_start_time']),
            filterEndTime: new DateTimeImmutable($data['filter_end_time']),
            createdAt: new DateTimeImmutable($data['created_at']),
            filterStatus: $data['filter_status'] ?? null,
            filterEndpointId: $data['filter_endpoint_id'] ?? null,
            filterInboundEndpointId: $data['filter_inbound_endpoint_id'] ?? null,
            direction: $data['direction'] ?? null,
            rowCount: $data['row_count'] ?? null,
            fileSizeBytes: $data['file_size_bytes'] ?? null,
            errorMessage: $data['error_message'] ?? null,
            startedAt: isset($data['started_at']) ? new DateTimeImmutable($data['started_at']) : null,
            completedAt: isset($data['completed_at']) ? new DateTimeImmutable($data['completed_at']) : null,
            expiresAt: isset($data['expires_at']) ? new DateTimeImmutable($data['expires_at']) : null,
        );
    }

    /**
     * Handle error responses from the API.
     *
     * @throws HookBridgeException
     */
    private function handleErrorResponse(\Psr\Http\Message\ResponseInterface $response): never
    {
        $statusCode = $response->getStatusCode();
        $body = $response->getBody()->getContents();

        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $code = $data['error']['code'] ?? 'UNKNOWN_ERROR';
            $message = $data['error']['message'] ?? "HTTP {$statusCode}";
            $requestId = $data['meta']['request_id'] ?? null;
            $details = $data['error']['details'] ?? null;
        } catch (\JsonException) {
            $code = 'UNKNOWN_ERROR';
            $details = null;
            $message = "HTTP {$statusCode}";
            $requestId = null;
        }

        throw match ($statusCode) {
            401 => new AuthenticationException($message, $requestId),
            404 => new NotFoundException($message, $requestId),
            400 => new ValidationException($message, $requestId),
            409 => $code === 'IDEMPOTENCY_MISMATCH'
                ? new IdempotencyException($message, $requestId)
                : new HookBridgeException($message, $code, $requestId, $statusCode),
            429 => $code === 'REPLAY_LIMIT_EXCEEDED'
                ? new ReplayLimitException($message, $requestId)
                : (str_ends_with($code, '_LIMIT_REACHED')
                    ? new HookBridgeException($message, $code, $requestId, $statusCode, $details)
                    : new RateLimitException(
                    $message,
                    $requestId,
                    isset($response->getHeader('Retry-After')[0])
                        ? (int) $response->getHeader('Retry-After')[0]
                        : null
                )),
            default => new HookBridgeException($message, $code, $requestId, $statusCode, $details),
        };
    }

    /**
     * Parse a message from API response.
     */
    private function parseMessage(array $data): Message
    {
        return new Message(
            id: $data['id'],
            projectId: $data['project_id'],
            endpointId: $data['endpoint_id'],
            status: $data['status'],
            attemptCount: $data['attempt_count'],
            replayCount: $data['replay_count'],
            contentType: $data['content_type'],
            sizeBytes: $data['size_bytes'],
            payloadSha256: $data['payload_sha256'],
            createdAt: new DateTimeImmutable($data['created_at']),
            updatedAt: new DateTimeImmutable($data['updated_at']),
            idempotencyKey: $data['idempotency_key'] ?? null,
            nextAttemptAt: isset($data['next_attempt_at'])
                ? new DateTimeImmutable($data['next_attempt_at'])
                : null,
            lastError: $data['last_error'] ?? null,
            responseStatus: $data['response_status'] ?? null,
            responseLatencyMs: $data['response_latency_ms'] ?? null,
            firstAttemptAt: isset($data['first_attempt_at']) ? new DateTimeImmutable($data['first_attempt_at']) : null,
            deliveredAt: isset($data['delivered_at']) ? new DateTimeImmutable($data['delivered_at']) : null,
            processingMs: $data['processing_ms'] ?? null,
            totalDeliveryMs: $data['total_delivery_ms'] ?? null,
            queueWaitMs: $data['queue_wait_ms'] ?? null,
            retentionHours: $data['retention_hours'] ?? null,
            deletedAt: isset($data['deleted_at']) ? new DateTimeImmutable($data['deleted_at']) : null,
            deletedByUserId: $data['deleted_by_user_id'] ?? null,
            deletedByApiKeyId: $data['deleted_by_api_key_id'] ?? null,
            eventType: $data['event_type'] ?? null,
            eventId: $data['event_id'] ?? null,
            isTest: $data['is_test'] ?? null,
            failedAt: isset($data['failed_at']) ? new DateTimeImmutable($data['failed_at']) : null,
        );
    }

    private function parseAttemptRecord(array $data): AttemptRecord
    {
        return new AttemptRecord(
            id: $data['id'],
            attemptNo: $data['attempt_no'],
            createdAt: new DateTimeImmutable($data['created_at']),
            responseStatus: $data['response_status'] ?? null,
            responseLatencyMs: $data['response_latency_ms'] ?? null,
            processingMs: $data['processing_ms'] ?? null,
            errorText: $data['error_text'] ?? null,
            responseHeaders: $data['response_headers'] ?? null,
            retryType: $data['retry_type'] ?? null,
            retryAfterSeconds: $data['retry_after_seconds'] ?? null,
            resolvedIp: $data['resolved_ip'] ?? null,
            requestHeaders: $data['request_headers'] ?? null,
            dnsMs: $data['dns_ms'] ?? null,
            tcpConnectMs: $data['tcp_connect_ms'] ?? null,
            tlsHandshakeMs: $data['tls_handshake_ms'] ?? null,
            ttfbMs: $data['ttfb_ms'] ?? null,
            transferMs: $data['transfer_ms'] ?? null,
            connReused: $data['conn_reused'] ?? null,
            responseBodyUrl: $data['response_body_url'] ?? null,
            responseBodyTruncated: $data['response_body_truncated'] ?? null,
        );
    }

    private function parsePullEndpoint(array $data): PullEndpoint
    {
        $counts = isset($data['counts']) && is_array($data['counts'])
            ? new PullEndpointCounts(
                stored: $data['counts']['stored'] ?? null,
                fetched: $data['counts']['fetched'] ?? null,
                delivered: $data['counts']['delivered'] ?? null,
                total: $data['counts']['total'] ?? null,
            )
            : null;

        return new PullEndpoint(
            id: $data['id'],
            mode: $data['mode'] ?? 'pull',
            ingestUrl: $data['ingest_url'],
            active: $data['active'],
            paused: $data['paused'],
            createdAt: new DateTimeImmutable($data['created_at']),
            updatedAt: new DateTimeImmutable($data['updated_at']),
            name: $data['name'] ?? null,
            description: $data['description'] ?? null,
            retentionDays: $data['retention_days'] ?? null,
            eventTypeSource: $data['event_type_source'] ?? null,
            eventTypePath: $data['event_type_path'] ?? null,
            counts: $counts,
            verifyStaticToken: $data['verify_static_token'] ?? null,
            tokenHeaderName: $data['token_header_name'] ?? null,
            tokenQueryParam: $data['token_query_param'] ?? null,
            verifyHmac: $data['verify_hmac'] ?? null,
            hmacHeaderName: $data['hmac_header_name'] ?? null,
            timestampHeaderName: $data['timestamp_header_name'] ?? null,
            timestampTtlSeconds: $data['timestamp_ttl_seconds'] ?? null,
            verifyIpAllowlist: $data['verify_ip_allowlist'] ?? null,
            allowedCidrs: $data['allowed_cidrs'] ?? null,
            ingestResponseCode: $data['ingest_response_code'] ?? null,
            idempotencyHeaderNames: $data['idempotency_header_names'] ?? null,
            hmacSignatureEncoding: $data['hmac_signature_encoding'] ?? null,
            hmacSignatureScheme: $data['hmac_signature_scheme'] ?? null,
        );
    }

    private function parseInboundMessage(array $data): InboundMessage
    {
        return new InboundMessage(
            id: $data['id'],
            projectId: $data['project_id'],
            inboundEndpointId: $data['inbound_endpoint_id'],
            status: $data['status'],
            attemptCount: $data['attempt_count'],
            replayCount: $data['replay_count'],
            receivedAt: new DateTimeImmutable($data['received_at']),
            updatedAt: new DateTimeImmutable($data['updated_at']),
            contentType: $data['content_type'] ?? null,
            sizeBytes: $data['size_bytes'] ?? null,
            payloadSha256: $data['payload_sha256'] ?? null,
            idempotencyKey: $data['idempotency_key'] ?? null,
            nextAttemptAt: isset($data['next_attempt_at'])
                ? new DateTimeImmutable($data['next_attempt_at'])
                : null,
            lastError: $data['last_error'] ?? null,
            responseStatus: $data['response_status'] ?? null,
            responseLatencyMs: $data['response_latency_ms'] ?? null,
            queueWaitMs: $data['queue_wait_ms'] ?? null,
            totalDeliveryMs: $data['total_delivery_ms'] ?? null,
            deliveredAt: isset($data['delivered_at']) ? new DateTimeImmutable($data['delivered_at']) : null,
            failedAt: isset($data['failed_at']) ? new DateTimeImmutable($data['failed_at']) : null,
            retentionHours: $data['retention_hours'] ?? null,
            deletedAt: isset($data['deleted_at']) ? new DateTimeImmutable($data['deleted_at']) : null,
            deletedByUserId: $data['deleted_by_user_id'] ?? null,
            deletedByApiKeyId: $data['deleted_by_api_key_id'] ?? null,
        );
    }

    /**
     * Parse a message summary from API response.
     */
    private function parseMessageSummary(array $data): MessageSummary
    {
        return new MessageSummary(
            messageId: $data['message_id'],
            endpoint: $data['endpoint'],
            status: $data['status'],
            attemptCount: $data['attempt_count'],
            createdAt: $data['created_at'],
            deliveredAt: $data['delivered_at'] ?? null,
            responseStatus: $data['response_status'] ?? null,
            responseLatencyMs: $data['response_latency_ms'] ?? null,
            lastError: $data['last_error'] ?? null,
            firstAttemptAt: $data['first_attempt_at'] ?? null,
            processingMs: $data['processing_ms'] ?? null,
            totalDeliveryMs: $data['total_delivery_ms'] ?? null,
            queueWaitMs: $data['queue_wait_ms'] ?? null,
            deletedAt: $data['deleted_at'] ?? null,
            eventType: $data['event_type'] ?? null,
            eventId: $data['event_id'] ?? null,
            isTest: $data['is_test'] ?? null,
        );
    }
}
