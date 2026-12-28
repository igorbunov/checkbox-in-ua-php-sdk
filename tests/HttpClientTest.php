<?php

declare(strict_types=1);

namespace igorbunov\Checkbox;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use igorbunov\Checkbox\Errors\InvalidCredentials;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Exercises the SDK's PSR-18 transport boundary with an in-memory client.
 */
final class HttpClientTest extends TestCase
{
    private const API_URL = 'https://checkbox.example/api/v1';

    public function testSendsCredentialsAndReusesTokenForSubsequentRequest(): void
    {
        $requests = [];
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use (&$requests): Response {
                $requests[] = $request;

                if (count($requests) === 1) {
                    return new Response(200, [], '{"access_token":"cashier-token"}');
                }

                return new Response(200, [], 'null');
            }
        );
        $api = CheckboxJsonApi::withHttpClient($this->createConfig(), $client);

        $api->signInCashier();
        $this->assertNull($api->getReceipt('receipt-id'));

        [$signInRequest, $getReceiptRequest] = $requests;
        $this->assertSame('POST', $signInRequest->getMethod());
        $this->assertSame(self::API_URL . '/cashier/signin', (string) $signInRequest->getUri());
        $this->assertSame('application/json', $signInRequest->getHeaderLine('Content-Type'));
        $this->assertSame('test-license', $signInRequest->getHeaderLine('X-License-Key'));
        $this->assertSame('test-client', $signInRequest->getHeaderLine('X-Client-Name'));
        $this->assertSame('test-version', $signInRequest->getHeaderLine('X-Client-Version'));
        $this->assertFalse($signInRequest->hasHeader('Authorization'));
        $this->assertJsonStringEqualsJsonString(
            '{"login":"test-login","password":"test-password"}',
            (string) $signInRequest->getBody()
        );

        $this->assertSame('GET', $getReceiptRequest->getMethod());
        $this->assertSame(self::API_URL . '/receipts/receipt-id', (string) $getReceiptRequest->getUri());
        $this->assertSame('Bearer cashier-token', $getReceiptRequest->getHeaderLine('Authorization'));
        $this->assertSame('', (string) $getReceiptRequest->getBody());
    }

    public function testMapsProviderErrorFromInjectedClient(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')
            ->willReturn(new Response(401, [], '{"message":"Invalid cashier credentials"}'));
        $api = CheckboxJsonApi::withHttpClient($this->createConfig(), $client);

        $this->expectException(InvalidCredentials::class);
        $this->expectExceptionMessage('Invalid cashier credentials');

        $api->signInCashier();
    }

    public function testPropagatesTransportFailureWithoutResendingRequest(): void
    {
        $failure = new ConnectException('Connection failed', new Request('POST', self::API_URL . '/cashier/signin'));
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willThrowException($failure);
        $api = CheckboxJsonApi::withHttpClient($this->createConfig(), $client);

        try {
            $api->signInCashier();
            $this->fail('Expected the transport failure to propagate.');
        } catch (ConnectException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    private function createConfig(): Config
    {
        return new Config([
            Config::API_URL => self::API_URL,
            Config::LICENSE_KEY => 'test-license',
            Config::HEADER_CLIENT_NAME => 'test-client',
            Config::HEADER_CLIENT_VERSION => 'test-version',
            Config::LOGIN => 'test-login',
            Config::PASSWORD => 'test-password',
        ]);
    }
}
