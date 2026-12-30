<?php

namespace Matecat\Core\Model\ConnectedServices\Oauth\Github;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Token\AccessToken;
use Matecat\TestHelpers\AbstractTest;
use Model\ConnectedServices\Oauth\Github\GithubFinal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class GithubFinalTest extends AbstractTest
{
    /** @var array<int, array<string, mixed>> */
    private array $history = [];

    /** @return array{email: string, primary: bool, verified: bool} */
    private static function address(string $email, bool $primary, bool $verified): array
    {
        return ['email' => $email, 'primary' => $primary, 'verified' => $verified];
    }

    /** @return array<string, array{?string, mixed, ?string}> */
    public static function addressLists(): array
    {
        return [
            'verified primary is not first' => [
                null,
                [self::address('first@example.org', false, false), self::address('main@example.org', true, true)],
                'main@example.org',
            ],
            'verified primary is not last' => [
                null,
                [self::address('main@example.org', true, true), self::address('other@example.org', false, true)],
                'main@example.org',
            ],
            'first address wins when verified, as before' => [
                null,
                [self::address('old@example.org', false, true), self::address('main@example.org', true, true)],
                'old@example.org',
            ],
            'primary not verified' => [
                null,
                [self::address('main@example.org', true, false), self::address('other@example.org', false, true)],
                null,
            ],
            'verified profile address wins over primary' => [
                'Public@example.org',
                [self::address('main@example.org', true, true), self::address('public@example.org', false, true)],
                'Public@example.org',
            ],
            'unverified profile address falls back to primary' => [
                'public@example.org',
                [self::address('public@example.org', false, false), self::address('main@example.org', true, true)],
                'main@example.org',
            ],
            'profile address not listed' => ['public@example.org', [], null],
            'malformed entries are skipped' => [
                null,
                ['text', ['primary' => true, 'verified' => true], ['email' => 'x@example.org', 'primary' => true], self::address('main@example.org', true, true)],
                'main@example.org',
            ],
            'missing flags count as false' => [
                null,
                [self::address('main@example.org', true, true), ['email' => 'a@example.org', 'primary' => true], ['email' => 'b@example.org', 'verified' => true]],
                'main@example.org',
            ],
            'answer is not a list' => [null, 'text', null],
        ];
    }

    #[Test]
    #[DataProvider('addressLists')]
    public function resolvesOnlyVerifiedAddresses(?string $profileEmail, mixed $addresses, ?string $expected): void
    {
        $owner = $this->client(['id' => 7, 'name' => 'Jane Doe', 'email' => $profileEmail], $addresses)
            ->getResourceOwner(new AccessToken(['access_token' => 'gh-token']));

        $details = $owner->toArray();
        $this->assertSame($expected, $details['email']);
        $this->assertSame('Jane Doe', $details['name']);

        $urls = array_map(fn(array $call): string => (string)$call['request']->getUri(), $this->history);
        $this->assertSame(['https://api.github.com/user', 'https://api.github.com/user/emails?per_page=100'], $urls);
        $this->assertStringContainsString('gh-token', $this->history[1]['request']->getHeaderLine('Authorization'));
    }

    /** @param array<string, mixed> $user */
    private function client(array $user, mixed $addresses): GithubFinal
    {
        $json = ['Content-Type' => 'application/json'];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, $json, json_encode($user, JSON_THROW_ON_ERROR)),
            is_array($addresses)
                ? new Response(200, $json, json_encode($addresses, JSON_THROW_ON_ERROR))
                : new Response(200, ['Content-Type' => 'text/plain'], (string)$addresses),
        ]));
        $stack->push(Middleware::history($this->history));

        return new GithubFinal(
            ['clientId' => 'id', 'clientSecret' => 'secret', 'redirectUri' => 'http://localhost'],
            ['httpClient' => new Client(['handler' => $stack])]
        );
    }
}
