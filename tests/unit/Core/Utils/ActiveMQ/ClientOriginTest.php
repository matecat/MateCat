<?php

namespace Matecat\Core\Utils\ActiveMQ;

use Matecat\TestHelpers\AbstractTest;
use PHPUnit\Framework\Attributes\Test;
use Utils\ActiveMQ\ClientOrigin;

class ClientOriginTest extends AbstractTest
{
    /**
     * The browser recomputes the value with SubtleCrypto, so the digest and its encoding are a
     * contract: lowercase hex sha256 of the id as sent.
     */
    #[Test]
    public function hashesTheClientIdAsLowercaseHexSha256(): void
    {
        $this->assertSame(
            '2cc6c3ae66b2bf5c9bd0dd2b453b7628cbf527d174c84033e2963c584cfd605d',
            ClientOrigin::fromClientId('tab-1')
        );
    }

    /**
     * A request without the parameter reads it as an empty string; that is "no tab", not a tab
     * whose id is empty.
     */
    #[Test]
    public function returnsNullWhenNoTabIsNamed(): void
    {
        $this->assertNull(ClientOrigin::fromClientId(null));
        $this->assertNull(ClientOrigin::fromClientId(''));
    }
}
