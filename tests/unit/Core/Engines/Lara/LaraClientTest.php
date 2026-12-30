<?php

declare(strict_types=1);

namespace Matecat\Core\Engines\Lara;

use Exception;
use Lara\AccessKey;
use Lara\Internal\HttpClient;
use Lara\LaraException;
use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionProperty;
use Utils\Engines\Lara\Headers;
use Utils\Engines\Lara\LaraClient;

class LaraClientTest extends AbstractTest
{
    /** @var list<array<string, string>> the extra headers the client held at each post() call */
    private array $headersAtPost = [];

    /**
     * @throws Exception
     */
    #[Test]
    public function qualityEstimationSendsThePurfectVersionOnThatRequestOnly(): void
    {
        $http = $this->httpClient();
        $http->expects(self::once())->method('post')
            ->with('/v2/detect/quality-estimation')
            ->willReturnCallback(fn(): array => $this->recordHeaders($http, ['score' => 0.91]));

        $result = $this->clientWith($http)->qualityEstimation('en-US', 'it-IT', 'Hello', 'Ciao', '3');

        self::assertSame(0.91, $result->getScore());
        self::assertSame('3', $this->headersAtPost[0][Headers::LARA_PURFECT_VERSION_HEADER] ?? null);
        self::assertArrayNotHasKey(Headers::LARA_PURFECT_VERSION_HEADER, $this->extraHeaders($http));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function qualityEstimationRemovesThePurfectVersionWhenLaraFails(): void
    {
        $http = $this->httpClient();
        $http->expects(self::once())->method('post')->willThrowException(new LaraException('failure', 500));

        try {
            $this->clientWith($http)->qualityEstimation('en-US', 'it-IT', 'Hello', 'Ciao', '3');
            self::fail('the Lara failure must reach the caller');
        } catch (LaraException) {
        }

        self::assertArrayNotHasKey(Headers::LARA_PURFECT_VERSION_HEADER, $this->extraHeaders($http));
    }

    /**
     * @throws Exception
     */
    #[Test]
    public function qualityEstimationWithoutPurfectVersionSendsNoHeader(): void
    {
        $http = $this->httpClient();
        $http->expects(self::once())->method('post')
            ->willReturnCallback(fn(): array => $this->recordHeaders($http, ['score' => 0.5]));

        $result = $this->clientWith($http)->qualityEstimation('en-US', 'it-IT', 'Hello', 'Ciao');

        self::assertSame(0.5, $result->getScore());
        self::assertArrayNotHasKey(Headers::LARA_PURFECT_VERSION_HEADER, $this->headersAtPost[0]);
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private function recordHeaders(HttpClient $http, array $response): array
    {
        $this->headersAtPost[] = $this->extraHeaders($http);

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function extraHeaders(HttpClient $http): array
    {
        return (new ReflectionProperty(HttpClient::class, 'extraHeaders'))->getValue($http);
    }

    /**
     * The SDK client built through its real constructor, which opens the curl handle its destructor
     * closes, with only post() mocked.
     *
     * @return HttpClient&MockObject
     */
    private function httpClient(): HttpClient&MockObject
    {
        return $this->getMockBuilder(HttpClient::class)
            ->setConstructorArgs(['https://example.test', new AccessKey('id', 'secret')])
            ->onlyMethods(['post'])
            ->getMock();
    }

    /**
     * @throws Exception
     */
    private function clientWith(HttpClient $http): LaraClient
    {
        $client = new LaraClient(new AccessKey('id', 'secret'));
        (new ReflectionProperty(LaraClient::class, 'client'))->setValue($client, $http);

        return $client;
    }
}
