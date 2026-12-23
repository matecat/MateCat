<?php

namespace Matecat\Core\Controllers\Api;

use Controller\API\Commons\SocketRequestContext;
use Klein\Request;
use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SocketRequestContextTest extends AbstractTest
{
    /**
     * A real Request, built from $_SERVER the way Klein builds it: its header lookup is
     * case-sensitive, and a stub would hide a misspelt name.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     * @param array<string, string> $server
     */
    private function request(array $get = [], array $post = [], array $server = []): Request
    {
        return new Request($get, $post, [], $server + ['REQUEST_METHOD' => 'DELETE']);
    }

    #[Test]
    public function readsTheClientIdFromTheHeader(): void
    {
        $this->assertSame('tab-1', SocketRequestContext::clientId($this->request(server: ['HTTP_X_CLIENT_ID' => 'tab-1'])));
    }

    #[Test]
    public function theHeaderWinsOverTheParameter(): void
    {
        $request = $this->request(get: ['client_id' => 'from-query'], server: ['HTTP_X_CLIENT_ID' => 'from-header']);

        $this->assertSame('from-header', SocketRequestContext::clientId($request));
    }

    #[Test]
    public function fallsBackToTheParameterForAnOlderEditor(): void
    {
        $this->assertSame('tab-1', SocketRequestContext::clientId($this->request(post: ['client_id' => 'tab-1'])));
    }

    #[Test]
    public function acceptsTheLongestTabIdNodeAccepts(): void
    {
        $id = str_repeat('a', 128);

        $this->assertSame($id, SocketRequestContext::clientId($this->request(post: ['client_id' => $id])));
    }

    /**
     * A lowercase 64-character hex id is a tab id, not a job room name: node's check is case-sensitive.
     */
    #[Test]
    public function acceptsALowercaseHexTabId(): void
    {
        $id = str_repeat('a1b2', 16);

        $this->assertSame($id, SocketRequestContext::clientId($this->request(post: ['client_id' => $id])));
    }

    #[Test]
    public function aMalformedHeaderIsNotReplacedByTheParameter(): void
    {
        $request = $this->request(post: ['client_id' => 'tab-1'], server: ['HTTP_X_CLIENT_ID' => '42']);

        $this->assertNull(SocketRequestContext::clientId($request));
    }

    #[Test]
    public function anEmptyHeaderFallsBackToTheParameter(): void
    {
        $request = $this->request(post: ['client_id' => 'tab-1'], server: ['HTTP_X_CLIENT_ID' => '']);

        $this->assertSame('tab-1', SocketRequestContext::clientId($request));
    }

    #[Test]
    public function readsTheParameterTheCallerNames(): void
    {
        $request = $this->request(post: ['client_id' => 'other', 'id_client' => 'tab-1']);

        $this->assertSame('tab-1', SocketRequestContext::clientId($request, SocketRequestContext::LEGACY_ID_CLIENT_PARAM));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function absentClientIds(): array
    {
        return [
            'nothing sent' => [[]],
            'an empty parameter' => [['client_id' => '']],
            'an array' => [['client_id' => ['tab-1']]],
            // The id names a socket room: it must not name a user's room or a job room.
            'a user room' => [['client_id' => '42']],
            'a job room' => [['client_id' => str_repeat('A1B2', 16)]],
            'a prefixed room' => [['client_id' => 'job:42']],
            'too long' => [['client_id' => str_repeat('a', 129)]],
            'a trailing newline' => [['client_id' => "tab-1\n"]],
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    #[Test]
    #[DataProvider('absentClientIds')]
    public function anAbsentOrMalformedClientIdIsNull(array $post): void
    {
        $this->assertNull(SocketRequestContext::clientId($this->request(post: $post)));
    }

    #[Test]
    public function readsTheRequestId(): void
    {
        $id = '0f8fad5b-d9cb-469f-a165-70867728950e';

        $this->assertSame($id, SocketRequestContext::requestId($this->request(post: ['request_id' => $id])));
    }

    #[Test]
    public function acceptsARequestIdOfSixtyFourCharacters(): void
    {
        $id = str_repeat('a', 64);

        $this->assertSame($id, SocketRequestContext::requestId($this->request(post: ['request_id' => $id])));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function rejectedRequestIds(): array
    {
        return [
            'absent' => [null],
            'empty' => [''],
            'too long' => [str_repeat('a', 65)],
            'markup' => ['<b>x</b>'],
            'a space' => ['a b'],
            'a trailing newline' => ["abc\n"],
            'an array' => [['abc']],
        ];
    }

    #[Test]
    #[DataProvider('rejectedRequestIds')]
    public function dropsARequestIdThatIsNotAPlainToken(mixed $requestId): void
    {
        $post = $requestId === null ? [] : ['request_id' => $requestId];

        $this->assertNull(SocketRequestContext::requestId($this->request(post: $post)));
    }
}
