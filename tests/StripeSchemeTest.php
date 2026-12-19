<?php

declare(strict_types=1);

namespace HookBridge\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use HookBridge\Exception\AuthenticationException;
use HookBridge\Exception\HookBridgeException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use HookBridge\HookBridge;
use HookBridge\Response\CreateSigningKeyResponse;
use HookBridge\Response\HealthResponse;
use HookBridge\Response\MessageSummary;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class StripeSchemeTest extends TestCase
{
    private function makeClient(array $responses, array &$history, string $property = 'client'): HookBridge
    {
        $client = new HookBridge('hb_test_mock_key', retries: 0);
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        $headers = $property === 'client' ? ['Authorization' => 'Bearer hb_test_mock_key'] : [];
        $http = new Client(['base_uri' => 'https://api.hookbridge.io', 'handler' => $stack, 'headers' => $headers + ['User-Agent' => 'hookbridge-php/' . HookBridge::VERSION]]);
        (new ReflectionClass($client))->getProperty($property)->setValue($client, $http);

        return $client;
    }

    private function json(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function body(array $history, int $i = 0): array
    {
        return json_decode((string) $history[$i]['request']->getBody(), true);
    }

    private function pullData(array $extra = []): array
    {
        return $extra + ['id' => 'pe_1', 'ingest_url' => 'https://in', 'active' => true, 'paused' => false, 'created_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z'];
    }

    public function testCreateInboundSendsAndParsesScheme(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json(['data' => ['id' => 'ib_1', 'ingest_url' => 'https://i', 'secret_token' => 's', 'created_at' => '2026-01-02T03:04:05Z', 'hmac_signature_scheme' => 'stripe']])], $history);

        $result = $client->createInboundEndpoint(name: 'n', verifyHmac: true, hmacSecret: 'whsec_x', hmacSignatureScheme: 'stripe');

        self::assertSame('stripe', $this->body($history)['hmac_signature_scheme']);
        self::assertSame('stripe', $result->hmacSignatureScheme);
    }

    public function testCreateInboundOmitsNullScheme(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json(['data' => ['id' => 'ib_1', 'ingest_url' => 'https://i', 'secret_token' => 's', 'created_at' => '2026-01-02T03:04:05Z']])], $history);

        $result = $client->createInboundEndpoint(name: 'n');

        self::assertArrayNotHasKey('hmac_signature_scheme', $this->body($history));
        self::assertNull($result->hmacSignatureScheme);
    }

    public function testGetInboundParsesScheme(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json(['data' => [
            'id' => 'ib_1', 'name' => 'n', 'active' => true, 'paused' => false, 'verify_static_token' => false, 'verify_hmac' => true,
            'verify_ip_allowlist' => false, 'ingest_response_code' => 200, 'signing_enabled' => false,
            'created_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-01T00:00:00Z', 'hmac_signature_scheme' => 'stripe',
        ]])], $history);

        self::assertSame('stripe', $client->getInboundEndpoint('ib_1')->hmacSignatureScheme);
    }

    public function testUpdateInboundSendsSchemeOnlyWhenGiven(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json(['data' => ['id' => 'ib_1', 'updated' => true]]),
            $this->json(['data' => ['id' => 'ib_1', 'updated' => true]]),
        ], $history);

        $client->updateInboundEndpoint('ib_1', ['hmac_signature_scheme' => 'stripe', 'hmac_secret' => 'whsec_x']);
        $client->updateInboundEndpoint('ib_1', ['name' => 'renamed']);

        self::assertSame('stripe', $this->body($history, 0)['hmac_signature_scheme']);
        self::assertArrayNotHasKey('hmac_signature_scheme', $this->body($history, 1));
    }

    public function testCreatePullSendsAndParsesScheme(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json(['data' => $this->pullData(['hmac_signature_scheme' => 'stripe', 'hmac_header_name' => 'Stripe-Signature'])])], $history);

        $result = $client->createPullEndpoint(verifyHmac: true, hmacSecret: 'whsec_x', hmacSignatureScheme: 'stripe');

        self::assertSame('stripe', $this->body($history)['hmac_signature_scheme']);
        self::assertSame('stripe', $result->hmacSignatureScheme);
    }

    public function testCreatePullOmitsNullScheme(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json(['data' => $this->pullData()])], $history);

        $result = $client->createPullEndpoint(name: 'n');

        self::assertArrayNotHasKey('hmac_signature_scheme', $this->body($history));
        self::assertNull($result->hmacSignatureScheme);
    }

    public function testGetAndUpdatePullParseScheme(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json(['data' => $this->pullData(['hmac_signature_scheme' => 'stripe'])]),
            $this->json(['data' => $this->pullData(['hmac_signature_scheme' => 'stripe'])]),
        ], $history);

        self::assertSame('stripe', $client->getPullEndpoint('pe_1')->hmacSignatureScheme);
        $updated = $client->updatePullEndpoint('pe_1', ['name' => 'renamed']);
        self::assertSame('stripe', $updated->hmacSignatureScheme);
        self::assertArrayNotHasKey('hmac_signature_scheme', $this->body($history, 1));
    }

    public function testHealthSendsNoAuthorizationAndParses(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json(['status' => 'healthy', 'service' => 'hookbridge-api', 'version' => '1.2.3', 'timestamp' => '2026-01-02T03:04:05Z'])], $history, 'publicClient');

        $health = $client->health();

        self::assertInstanceOf(HealthResponse::class, $health);
        self::assertSame('healthy', $health->status);
        self::assertSame('hookbridge-api', $health->service);
        self::assertSame('1.2.3', $health->version);
        self::assertSame('2026-01-02', $health->timestamp->format('Y-m-d'));
        $request = $history[0]['request'];
        self::assertSame('/health', $request->getUri()->getPath());
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertSame('hookbridge-php/' . HookBridge::VERSION, $request->getHeaderLine('User-Agent'));
    }

    public function testRealPublicClientHasNoAuthorizationHeader(): void
    {
        $client = new HookBridge('hb_test_mock_key', retries: 0, clientName: 'tester');
        $http = (new ReflectionClass($client))->getProperty('publicClient')->getValue($client);

        $headers = $http->getConfig('headers');

        self::assertArrayNotHasKey('Authorization', $headers);
        self::assertSame('hookbridge-php/' . HookBridge::VERSION, $headers['User-Agent']);
        self::assertSame('tester', $headers['X-Hookbridge-Client']);
    }

    public function testHealthThroughRealConstructorSendsNoAuthorization(): void
    {
        $client = new HookBridge('hb_test_mock_key', retries: 0);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([$this->json(['status' => 'healthy', 'service' => 's', 'version' => 'v', 'timestamp' => '2026-01-02T03:04:05Z'])]));
        $stack->push(Middleware::history($history));
        $http = (new ReflectionClass($client))->getProperty('publicClient')->getValue($client);
        $config = new ReflectionProperty(Client::class, 'config');
        $config->setValue($http, ['handler' => $stack] + $config->getValue($http));

        $client->health();

        $request = $history[0]['request'];
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertSame('hookbridge-php/' . HookBridge::VERSION, $request->getHeaderLine('User-Agent'));
    }

    public static function malformedHealthBodies(): array
    {
        return [
            'empty object' => [[]],
            'missing timestamp' => [['status' => 'healthy', 'service' => 's', 'version' => 'v']],
            'bad timestamp' => [['status' => 'healthy', 'service' => 's', 'version' => 'v', 'timestamp' => 'not a date']],
        ];
    }

    #[DataProvider('malformedHealthBodies')]
    public function testHealthMalformedBodyThrowsHookBridgeException(array $body): void
    {
        $history = [];
        $client = $this->makeClient([$this->json($body)], $history, 'publicClient');

        $this->expectException(HookBridgeException::class);
        $client->health();
    }

    public function testHealthNon2xxThrows(): void
    {
        $history = [];
        $client = $this->makeClient([$this->json(['error' => ['code' => 'UNAUTHORIZED', 'message' => 'nope']], 401)], $history, 'publicClient');

        $this->expectException(AuthenticationException::class);
        $client->health();
    }

    public function testRotateEndpointSecretIsRemoved(): void
    {
        self::assertFalse(method_exists(HookBridge::class, 'rotateEndpointSecret'));
        self::assertFalse(class_exists('HookBridge\\Response\\RotateSecretResponse'));
    }

    public function testSigningKeyCreationReturnsCreateSigningKeyResponse(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json(['data' => ['id' => 'sk_1', 'signing_secret' => 'sec']]),
            $this->json(['data' => ['id' => 'sk_2', 'signing_secret' => 'sec']]),
        ], $history);

        self::assertInstanceOf(CreateSigningKeyResponse::class, $client->createEndpointSigningKey('ep_1'));
        self::assertInstanceOf(CreateSigningKeyResponse::class, $client->createInboundSigningKey('ib_1'));
    }

    public function testDlqItemsHaveNoFailedAt(): void
    {
        self::assertFalse(property_exists(MessageSummary::class, 'failedAt'));
    }

    public function testDeleteResultsParse(): void
    {
        $history = [];
        $client = $this->makeClient([
            $this->json(['data' => ['id' => 'ep_1', 'deleted' => true]]),
            $this->json(['data' => ['deleted' => true]]),
        ], $history);

        $endpoint = $client->deleteEndpoint('ep_1');
        $key = $client->deleteAPIKey('key_1');

        self::assertTrue($endpoint->deleted);
        self::assertSame('ep_1', $endpoint->id);
        self::assertTrue($key->deleted);
        self::assertNull($key->id);
    }
}
