<?php

namespace Matecat\Core\Model\Users\Identity;

use Matecat\TestHelpers\AbstractTest;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\Users\Identity\UserIdentityDao;
use PHPUnit\Framework\Attributes\Test;

class UserIdentityDaoTest extends AbstractTest
{
    private static function remoteUser(string $provider, string $issuer, string $subject): ProviderUser
    {
        $remoteUser = new ProviderUser();
        $remoteUser->provider = $provider;
        $remoteUser->issuer = $issuer;
        $remoteUser->subject = $subject;

        return $remoteUser;
    }

    #[Test]
    public function identityKeyIsStableAndIgnoresTheEmail(): void
    {
        $remoteUser = self::remoteUser('microsoft', 'tenant', 'subject');
        $remoteUser->email = 'jane@example.org';

        $this->assertSame(hash('sha256', "microsoft\ntenant\nsubject"), UserIdentityDao::identityKey($remoteUser));
    }

    #[Test]
    public function identityKeySeparatesAccountsThatOnlyLookAlike(): void
    {
        $keys = array_map(UserIdentityDao::identityKey(...), [
            self::remoteUser('microsoft', 'tenant', 'subject'),
            self::remoteUser('microsoft', 'tenant', 'Subject'),
            self::remoteUser('microsoft', 'other', 'subject'),
            self::remoteUser('microsoft', '', 'tenantsubject'),
            self::remoteUser('github', 'tenant', 'subject'),
        ]);

        $this->assertCount(5, array_unique($keys));
    }
}
