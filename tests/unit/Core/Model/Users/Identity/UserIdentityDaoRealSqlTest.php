<?php

namespace Matecat\Core\Model\Users\Identity;

use Matecat\TestHelpers\AbstractTest;
use Matecat\TestHelpers\RealSqlDaoTestTrait;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\Users\Identity\UserIdentityDao;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('PersistenceNeeded')]
#[Group('DaoRealSql')]
class UserIdentityDaoRealSqlTest extends AbstractTest
{
    use RealSqlDaoTestTrait;

    private UserIdentityDao $dao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertDbWriteGuard();
        $this->startRealSql(['user_identities', 'users']);

        $this->dao = new UserIdentityDao($this->realSqlDb());
        $this->assertDaoUsesTestConnection($this->dao);
    }

    protected function tearDown(): void
    {
        $this->finishRealSql();
        parent::tearDown();
    }

    private function remoteUser(string $subject): ProviderUser
    {
        $remoteUser = new ProviderUser();
        $remoteUser->provider = 'microsoft';
        $remoteUser->issuer = 'tenant';
        $remoteUser->subject = $subject;

        return $remoteUser;
    }

    #[Test]
    public function linksFindsAndMovesAnIdentity(): void
    {
        $subject = 'Rsq' . bin2hex(random_bytes(8));
        $remoteUser = $this->remoteUser($subject);
        $this->assertNull($this->dao->findByRemoteUser($remoteUser));

        $this->dao->link($remoteUser, 900001);
        $this->fixtures->trackExisting('user_identities', ['identity_key' => UserIdentityDao::identityKey($remoteUser)]);

        $identity = $this->dao->findByRemoteUser($remoteUser);
        $this->assertNotNull($identity);
        $this->assertSame(900001, $identity->uid);
        $this->assertSame('microsoft', $identity->provider);
        $this->assertSame('tenant', $identity->issuer);
        $this->assertSame($subject, $identity->subject);
        $this->assertNull($this->dao->findByRemoteUser($this->remoteUser(strtolower($subject))));

        $this->dao->link($remoteUser, 900002);
        $this->assertSame(900002, $this->dao->findByRemoteUser($remoteUser)?->uid);
    }

    #[Test]
    public function aLinkToAnExistingUserIsNotMoved(): void
    {
        $owner = (int)$this->fixtures->makeUser()['uid'];
        $other = (int)$this->fixtures->makeUser()['uid'];
        $remoteUser = $this->remoteUser('Rsq' . bin2hex(random_bytes(8)));

        $this->dao->link($remoteUser, $owner);
        $this->fixtures->trackExisting('user_identities', ['identity_key' => UserIdentityDao::identityKey($remoteUser)]);
        $this->dao->link($remoteUser, $other);

        $this->assertSame($owner, $this->dao->findByRemoteUser($remoteUser)?->uid);
    }
}
