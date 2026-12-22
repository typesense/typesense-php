<?php

namespace Tests\Feature;

use Tests\TestCase;
use Typesense\ApiCall;
use Typesense\Lib\Configuration;
use Typesense\Exceptions\ServerError;
use Typesense\Exceptions\RequestMalformed;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\ServiceUnavailable;
use Http\Client\Exception\HttpException;
use Http\Client\Exception\TransferException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Typesense\Exceptions\TypesenseClientError;

class ApiCallRetryTest extends TestCase
{
    private function createJsonResponseMock(string $json, int $statusCode = 200): ResponseInterface
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('__toString')->willReturn($json);
        $stream->method('getContents')->willReturn($json);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($statusCode);
        $response->method('getBody')->willReturn($stream);

        return $response;
    }

    public function testExceptionsCarryTheHttpStatusCode(): void
    {
        $config  = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
            ],
            'client' => $this->createMock(ClientInterface::class),
        ]);
        $apiCall = new ApiCall($config);

        foreach ([0, 400, 401, 403, 404, 408, 409, 422, 429, 500, 502, 503, 504] as $statusCode) {
            $exception = $apiCall->getException($statusCode);

            $this->assertSame($statusCode, $exception->getCode());
            $this->assertSame('', $exception->getMessage());
        }
    }

    public function testThrownExceptionsCarryTheStatusCodeAndTheServerMessage(): void
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects($this->once())
            ->method('sendRequest')
            ->willReturn($this->createJsonResponseMock('{"message": "Not found."}', 404));

        $config  = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
            ],
            'client' => $httpClient,
        ]);
        $apiCall = new ApiCall($config);

        try {
            $apiCall->get('/collections/missing', []);
            $this->fail('Expected an ObjectNotFound exception.');
        } catch (ObjectNotFound $exception) {
            $this->assertSame(404, $exception->getCode());
            $this->assertSame('Not found.', $exception->getMessage());
        }
    }

    public function testRetriesOnHttpExceptionWithNon408Status(): void
    {
        $callCount = 0;
        $expectedCalls = 3;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount, $expectedCalls) {
                $callCount++;

                if ($callCount < $expectedCalls) {
                    $response = $this->createMock(ResponseInterface::class);
                    $response->method('getStatusCode')->willReturn(500);
                    throw new HttpException('Server error', $this->createMock(RequestInterface::class), $response);
                } else {
                    return $this->createJsonResponseMock('{"success": true}');
                }
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node3', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $result = $apiCall->get('/test', []);

        $this->assertEquals(['success' => true], $result);
        $this->assertEquals($expectedCalls, $callCount);
    }

    public function testRetriesExhaustedThrowsLastException(): void
    {
        $callCount = 0;
        $expectedCalls = 3;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(500);
                throw new HttpException('Server error', $this->createMock(RequestInterface::class), $response);
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $this->expectException(ServerError::class);
        $this->expectExceptionMessage('Server error');

        $apiCall->get('/test', []);

        $this->assertEquals($expectedCalls, $callCount);
    }

    public function testRetriesOnTypesenseClientError(): void
    {
        $callCount = 0;
        $expectedCalls = 1;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount, $expectedCalls) {
                $callCount++;

                if ($callCount < $expectedCalls) {
                    throw new RequestMalformed('Bad request');
                } else {
                    return $this->createJsonResponseMock('{"success": true}');
                }
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node3', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        try {
            $apiCall->get('/test', []);
        } catch (ServerError $e) {
        }

        $this->assertEquals($expectedCalls, $callCount);
    }

    public function testRetriesOnHttpClientException(): void
    {
        $callCount = 0;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function () use (&$callCount) {
                $callCount++;

                if ($callCount === 1) {
                    throw new TransferException('Connection error');
                }

                if ($callCount === 2) {
                    throw new class extends RuntimeException implements ClientExceptionInterface {
                    };
                }

                return $this->createJsonResponseMock('{"success": true}');
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node3', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'retry_interval_seconds' => 0,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $result = $apiCall->get('/test', []);

        $this->assertEquals(['success' => true], $result);
        $this->assertSame(3, $callCount);
    }

    public function testRetriesWhenReadingTheResponseBodyFails(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('__toString')->willThrowException(new RuntimeException('Connection lost'));

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn($stream);

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturn($response, $this->createJsonResponseMock('{"success": true}'));

        $config  = new Configuration([
            'api_key' => 'test-key',
            'nearest_node' => ['host' => 'nearest', 'port' => 8108, 'protocol' => 'http'],
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
            ],
            'num_retries' => 1,
            'retry_interval_seconds' => 0,
            'client' => $httpClient,
        ]);
        $apiCall = new ApiCall($config);

        $this->assertSame(['success' => true], $apiCall->get('/test', []));
        $this->assertFalse($config->getNearestNode()->isHealthy());
        $this->assertTrue($config->getNodes()[0]->isHealthy());
    }

    public function testApplicationExceptionDoesNotRetryTheWriteOrMarkTheNodeUnhealthy(): void
    {
        $failure    = new RuntimeException('Could not write to the log');
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects($this->once())
            ->method('sendRequest')
            ->willThrowException($failure);

        $config  = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
            ],
            'num_retries' => 1,
            'retry_interval_seconds' => 0,
            'client' => $httpClient,
        ]);
        $apiCall = new ApiCall($config);

        $caught = null;
        try {
            $apiCall->post('/collections/books/documents', ['title' => 'Test']);
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertTrue($config->getNodes()[0]->isHealthy());
    }

    public function testSkips408TimeoutErrorsAndContinuesRetrying(): void
    {
        $callCount = 0;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                if ($callCount === 1) {
                    $response = $this->createMock(ResponseInterface::class);
                    $response->method('getStatusCode')->willReturn(408);
                    throw new HttpException('Request timeout', $this->createMock(RequestInterface::class), $response);
                } elseif ($callCount === 2) {
                    $response = $this->createMock(ResponseInterface::class);
                    $response->method('getStatusCode')->willReturn(500);
                    throw new HttpException('Server error', $this->createMock(RequestInterface::class), $response);
                } else {
                    return $this->createJsonResponseMock('{"success": true}');
                }
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node3', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $result = $apiCall->get('/test', []);

        $this->assertEquals(['success' => true], $result);
        $this->assertEquals(3, $callCount);
    }

    public function testNodeHealthCheckAfterExceptions(): void
    {
        $callCount = 0;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(500);
                throw new HttpException('Server error', $this->createMock(RequestInterface::class), $response);
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $node1 = $config->getNodes()[0];
        $node2 = $config->getNodes()[1];

        $this->assertTrue($node1->isHealthy());
        $this->assertTrue($node2->isHealthy());

        try {
            $apiCall->get('/test', []);
        } catch (ServerError $e) {
            $this->assertFalse($node1->isHealthy());
            $this->assertFalse($node2->isHealthy());
        }

        $this->assertEquals(3, $callCount);
    }

    public function test400ErrorsAreNotRetried(): void
    {
        $callCount = 0;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(400);
                throw new HttpException('Bad Request', $this->createMock(RequestInterface::class), $response);
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $this->expectException(\Typesense\Exceptions\RequestMalformed::class);
        $this->expectExceptionMessage('Bad Request');

        $apiCall->get('/test', []);

        $this->assertEquals(1, $callCount);
    }

    public function test401ErrorsAreNotRetried(): void
    {
        $callCount = 0;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(401);
                throw new HttpException('Unauthorized', $this->createMock(RequestInterface::class), $response);
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $this->expectException(\Typesense\Exceptions\RequestUnauthorized::class);
        $this->expectExceptionMessage('Unauthorized');

        $apiCall->get('/test', []);

        $this->assertEquals(1, $callCount);
    }

    public function test404ErrorsAreNotRetried(): void
    {
        $callCount = 0;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(404);
                throw new HttpException('Not Found', $this->createMock(RequestInterface::class), $response);
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $this->expectException(\Typesense\Exceptions\ObjectNotFound::class);
        $this->expectExceptionMessage('Not Found');

        $apiCall->get('/test', []);

        $this->assertEquals(1, $callCount);
    }

    public function test408ErrorsAreSkippedAndRetryingContinues(): void
    {
        $callCount = 0;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                if ($callCount === 1) {
                    $response = $this->createMock(ResponseInterface::class);
                    $response->method('getStatusCode')->willReturn(408);
                    throw new HttpException('Request timeout', $this->createMock(RequestInterface::class), $response);
                } else {
                    return $this->createJsonResponseMock('{"success": true}');
                }
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $result = $apiCall->get('/test', []);

        $this->assertEquals(['success' => true], $result);
        $this->assertEquals(2, $callCount);
    }

    public function testDoesNotSleepOnFinalRetryAttempt(): void
    {
        $callCount = 0;
        $retryIntervalSeconds = 0.1;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(500);
                throw new HttpException('Server error', $this->createMock(RequestInterface::class), $response);
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'retry_interval_seconds' => $retryIntervalSeconds,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $startTime = microtime(true);

        try {
            $apiCall->get('/test', []);
        } catch (ServerError $e) {
        }

        $endTime = microtime(true);
        $actualDuration = $endTime - $startTime;

        //  2 sleep intervals (between 1st->2nd and 2nd->3rd attempts)
        //  no sleep after the final (3rd) attempt
        $expectedDuration = $retryIntervalSeconds * 2;

        $tolerance = 0.05;

        $this->assertEquals(3, $callCount, 'Should make exactly 3 attempts');
        $this->assertLessThan(
            $expectedDuration + $tolerance,
            $actualDuration,
            "Execution took too long ({$actualDuration}s), suggesting sleep was called on final attempt"
        );
        $this->assertGreaterThan(
            $expectedDuration - $tolerance,
            $actualDuration,
            "Execution was too fast ({$actualDuration}s), suggesting sleep intervals were skipped"
        );
    }

    public function testThrowsTypesenseClientErrorWhenSuccessResponseContainsInvalidJson(): void
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function () {
                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(200);
                $stream = $this->createMock(StreamInterface::class);
                $stream->method('__toString')->willReturn('{invalid json');
                $stream->method('getContents')->willReturn('{invalid json');
                $response->method('getBody')->willReturn($stream);
                return $response;
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 0,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        try {
            $apiCall->get('/test', []);
            $this->fail('Expected TypesenseClientError to be thrown');
        } catch (TypesenseClientError $exception) {
            $this->assertStringContainsString('HTTP 200 response is not valid JSON:', $exception->getMessage());
            $this->assertStringContainsString('{invalid json', $exception->getMessage());
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    public function testDrainedResponseBodyStillDecodesWithoutRetrying(): void
    {
        $callCount = 0;

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('__toString')->willReturn('{"ok": true}');
        $stream->method('getContents')->willReturn('');

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn(200);
        $response->method('getBody')->willReturn($stream);

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount, $response) {
                $callCount++;

                return $response;
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http']
            ],
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        $result = $apiCall->get('/health', []);

        $this->assertSame(['ok' => true], $result);
        $this->assertSame(1, $callCount);
    }

    public function testEvery408AttemptStillThrowsInsteadOfReturningNothing(): void
    {
        $callCount = 0;

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() use (&$callCount) {
                $callCount++;

                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(408);
                throw new HttpException('Request timeout', $this->createMock(RequestInterface::class), $response);
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'retry_interval_seconds' => 0,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        try {
            $result = $apiCall->get('/test', []);
            $this->fail('Expected a TypesenseClientError, got ' . var_export($result, true));
        } catch (TypesenseClientError $exception) {
            $this->assertSame(408, $exception->getCode());
            $this->assertSame('Request timeout', $exception->getMessage());
        }

        $this->assertSame(3, $callCount);
    }

    public function testSearchSurfacesATimeoutWhenEveryAttemptReturns408(): void
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function() {
                $response = $this->createMock(ResponseInterface::class);
                $response->method('getStatusCode')->willReturn(408);
                throw new HttpException('Request timeout', $this->createMock(RequestInterface::class), $response);
            });

        $client = new \Typesense\Client([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 1,
            'retry_interval_seconds' => 0,
            'client' => $httpClient
        ]);

        $this->expectException(TypesenseClientError::class);

        $client->collections['books']->documents->search(['q' => '*', 'query_by' => 'title']);
    }

    public function testThrowsTheLastErrorWhenEveryAttemptReturns5xx(): void
    {
        $expectedExceptions = [
            500 => ServerError::class,
            502 => TypesenseClientError::class,
            503 => ServiceUnavailable::class,
        ];

        foreach ($expectedExceptions as $statusCode => $expectedException) {
            $callCount = 0;

            $httpClient = $this->createMock(ClientInterface::class);
            $httpClient->method('sendRequest')
                ->willReturnCallback(function () use (&$callCount, $statusCode) {
                    $callCount++;

                    return $this->createJsonResponseMock(
                        '{"message": "Attempt ' . $callCount . ' failed."}',
                        $statusCode
                    );
                });

            $config = new Configuration([
                'api_key' => 'test-key',
                'nodes' => [
                    ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                    ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
                ],
                'num_retries' => 2,
                'retry_interval_seconds' => 0.001,
                'client' => $httpClient
            ]);

            $apiCall = new ApiCall($config);

            try {
                $apiCall->get('/test', []);
                $this->fail("Expected a {$expectedException} for HTTP {$statusCode}.");
            } catch (TypesenseClientError $exception) {
                $this->assertSame($expectedException, get_class($exception));
                $this->assertSame($statusCode, $exception->getCode());
                $this->assertSame('Attempt 3 failed.', $exception->getMessage());
            }

            $this->assertSame(3, $callCount);
        }
    }

    public function test5xxResponseMarksTheNodeUnhealthy(): void
    {
        $requestedHosts = [];

        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')
            ->willReturnCallback(function (RequestInterface $request) use (&$requestedHosts) {
                $requestedHosts[] = $request->getUri()->getHost();

                if ($request->getUri()->getHost() === 'node2') {
                    return $this->createJsonResponseMock('{"message": "Not Ready or Lagging"}', 503);
                }

                return $this->createJsonResponseMock('{"success": true}');
            });

        $config = new Configuration([
            'api_key' => 'test-key',
            'nodes' => [
                ['host' => 'node1', 'port' => 8108, 'protocol' => 'http'],
                ['host' => 'node2', 'port' => 8108, 'protocol' => 'http']
            ],
            'num_retries' => 2,
            'retry_interval_seconds' => 0.001,
            'randomize_nodes' => false,
            'client' => $httpClient
        ]);

        $apiCall = new ApiCall($config);

        // Nodes are picked round-robin, so the first request starts on node2
        $this->assertEquals(['success' => true], $apiCall->get('/test', []));
        $this->assertTrue($config->getNodes()[0]->isHealthy());
        $this->assertFalse($config->getNodes()[1]->isHealthy());

        // node2 is next in line, but is skipped until its health check is due
        $this->assertEquals(['success' => true], $apiCall->get('/test', []));

        $this->assertSame(['node2', 'node1', 'node1'], $requestedHosts);
    }
}
