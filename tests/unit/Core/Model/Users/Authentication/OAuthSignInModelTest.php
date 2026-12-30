<?php

namespace Matecat\Core\Model\Users\Authentication;

use Matecat\TestHelpers\AbstractTest;
use Model\ConnectedServices\Oauth\OauthTokenEncryption;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\DataAccess\IDatabase;
use Model\Teams\TeamDao;
use Model\Users\Authentication\OAuthSignInModel;
use Model\Users\Identity\UserIdentityDao;
use Model\Users\Identity\UserIdentityStruct;
use Model\Users\MetadataDao;
use Model\Users\MetadataStruct;
use Model\Users\RedeemableProject;
use Model\Users\UserDao;
use Model\Users\UserStruct;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionProperty;
use Utils\Session\ArraySessionStore;

/**
 * Leaves out the effects that reach the browser and the mailbox, and records them.
 */
class TestableOAuthSignInModel extends OAuthSignInModel
{
    public bool $welcomeEmailSent = false;
    public ?int $authenticatedUid = null;

    protected function _authenticateUser(): void
    {
        $this->authenticatedUid = $this->user->uid;
    }

    protected function _welcomeNewUser(): void
    {
        $this->welcomeEmailSent = true;
    }

    protected function createRedeemableProject(): RedeemableProject
    {
        $teamDao = new TeamDao(obtainTestDatabase());

        return new class($this->user, $this->session, $teamDao) extends RedeemableProject {
            public function tryToRedeem(): void { /* no-op in tests */ }
        };
    }
}

#[AllowMockObjectsWithoutExpectations]
class OAuthSignInModelTest extends AbstractTest
{
    private UserDao&MockObject $userDao;
    private MetadataDao&MockObject $metadataDao;
    private UserIdentityDao&MockObject $identityDao;
    private ProviderUser $remoteUser;

    protected function setUp(): void
    {
        parent::setUp();

        $encryption = $this->createStub(OauthTokenEncryption::class);
        $encryption->method('encrypt')->willReturnCallback(fn(string $text): string => "encrypted:$text");
        (new ReflectionProperty(OauthTokenEncryption::class, 'instance'))->setValue(null, $encryption);

        $this->userDao = $this->createMock(UserDao::class);
        $this->metadataDao = $this->createMock(MetadataDao::class);
        $this->identityDao = $this->createMock(UserIdentityDao::class);

        $this->remoteUser = new ProviderUser();
        $this->remoteUser->provider = 'google';
        $this->remoteUser->subject = 'g-1';
        $this->remoteUser->email = 'jane@example.org';
        $this->remoteUser->emailVerified = true;
        $this->remoteUser->name = 'Jane';
        $this->remoteUser->lastName = 'Doe';
        $this->remoteUser->authToken = 'token';
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(OauthTokenEncryption::class, 'instance'))->setValue(null, null);
        parent::tearDown();
    }

    private function model(): TestableOAuthSignInModel
    {
        $database = $this->createStub(IDatabase::class);
        $teamDao = $this->createStub(TeamDao::class);
        $teamDao->method('getDatabaseHandler')->willReturn($database);

        return new TestableOAuthSignInModel(
            new ArraySessionStore(), $this->remoteUser, $this->userDao, $this->metadataDao, $teamDao, $this->identityDao
        );
    }

    private static function storedUser(int $uid, string $email): UserStruct
    {
        return new UserStruct(['uid' => $uid, 'email' => $email, 'first_name' => 'Stored', 'last_name' => 'User']);
    }

    private function linkedTo(int $uid): void
    {
        $identity = new UserIdentityStruct();
        $identity->uid = $uid;
        $this->identityDao->method('findByRemoteUser')->with($this->remoteUser)->willReturn($identity);
    }

    #[Test]
    public function takesTheUserFromTheProvider(): void
    {
        $this->userDao->expects($this->never())->method($this->anything());
        $user = $this->model()->getUser();

        $this->assertSame(['jane@example.org', 'Jane', 'Doe'], [$user->email, $user->first_name, $user->last_name]);
    }

    #[Test]
    public function namesAnAccountWithoutAName(): void
    {
        $this->userDao->expects($this->never())->method($this->anything());
        $this->remoteUser->name = '';
        $this->remoteUser->lastName = null;
        $user = $this->model()->getUser();

        $this->assertSame(['Anonymous', 'User'], [$user->first_name, $user->last_name]);
    }

    #[Test]
    public function anUnverifiedAddressSignsNobodyInAndTouchesNothing(): void
    {
        $this->remoteUser->emailVerified = false;
        $this->identityDao->method('findByRemoteUser')->willReturn(null);
        $this->identityDao->expects($this->never())->method('link');
        $this->userDao->expects($this->never())->method($this->anything());
        $this->metadataDao->expects($this->never())->method($this->anything());

        $model = $this->model();

        $this->assertFalse($model->signIn());
        $this->assertNull($model->authenticatedUid);
        $this->assertFalse($model->welcomeEmailSent);
    }

    #[Test]
    public function aLinkedAccountSignsInWhateverItsEmailSays(): void
    {
        $this->remoteUser->emailVerified = false;
        $this->linkedTo(42);

        $stored = self::storedUser(42, 'old@example.org');
        $stored->oauth_access_token = 'previous';

        $this->userDao->method('getByUid')->with(42)->willReturn($stored);
        $this->userDao->expects($this->never())->method('getByEmail');
        $this->userDao->expects($this->once())->method('updateStruct')->with(
            new UserStruct(['uid' => 42, 'oauth_access_token' => 'encrypted:"token"']),
            ['fields' => ['oauth_access_token']]
        );
        $this->userDao->expects($this->once())->method('destroyCache')->with($stored);
        $this->identityDao->expects($this->never())->method('link');
        $this->metadataDao->expects($this->once())->method('set')->with(42, 'oauth_provider', 'google');

        $model = $this->model();

        $this->assertTrue($model->signIn());
        $this->assertSame(42, $model->authenticatedUid);
        $this->assertSame('old@example.org', $model->getUser()->email);
        $this->assertSame('encrypted:"token"', $model->getUser()->oauth_access_token);
        $this->assertFalse($model->welcomeEmailSent);
    }

    #[Test]
    public function aVerifiedAddressLinksTheExistingUser(): void
    {
        $this->identityDao->method('findByRemoteUser')->willReturn(null);
        $this->identityDao->expects($this->once())->method('link')->with($this->remoteUser, 7);
        $this->userDao->method('getByEmail')->with('jane@example.org')->willReturn(self::storedUser(7, 'jane@example.org'));
        $this->userDao->expects($this->never())->method('insertStruct');
        $this->metadataDao->expects($this->once())->method('set');

        $model = $this->model();

        $this->assertTrue($model->signIn());
        $this->assertSame(7, $model->authenticatedUid);
        $this->assertTrue($model->welcomeEmailSent, 'a user who never signed in is welcomed');
    }

    #[Test]
    public function aVerifiedAddressNobodyUsesCreatesAndLinksAUser(): void
    {
        $this->identityDao->method('findByRemoteUser')->willReturn(null);
        $this->identityDao->expects($this->once())->method('link')->with($this->remoteUser, 99);
        $this->userDao->method('getByEmail')->willReturn(null);
        $this->userDao->expects($this->once())->method('insertStruct')->willReturn(99);
        $this->metadataDao->expects($this->once())->method('set');

        $model = $this->model();

        $this->assertTrue($model->signIn());
        $this->assertSame(99, $model->authenticatedUid);
        $this->assertNotNull($model->getUser()->create_date);
        $this->assertTrue($model->welcomeEmailSent);
    }

    #[Test]
    public function aLinkToADeletedUserIsMadeAgain(): void
    {
        $this->linkedTo(41);
        $this->userDao->method('getByUid')->willReturn(null);
        $this->userDao->method('getByEmail')->willReturn(self::storedUser(7, 'jane@example.org'));
        $this->identityDao->expects($this->once())->method('link')->with($this->remoteUser, 7);
        $this->metadataDao->expects($this->once())->method('set');

        $this->assertTrue($this->model()->signIn());
    }

    /** @return array<string, array{?string, ?string, ?bool, bool}> pass, confirmed at, answer of the DAO (null: not asked), dropped */
    public static function passwords(): array
    {
        return [
            'never confirmed' => ['hash', null, true, true],
            'confirmed meanwhile by a password reset' => ['hash', null, false, false],
            'confirmed' => ['hash', '2026-01-01 00:00:00', null, false],
            'no password' => [null, null, null, false],
        ];
    }

    #[Test]
    #[DataProvider('passwords')]
    public function dropsOnlyAPasswordNobodyConfirmed(?string $pass, ?string $confirmedAt, ?bool $daoAnswer, bool $dropped): void
    {
        $stored = self::storedUser(7, 'jane@example.org');
        $stored->pass = $pass;
        $stored->salt = 'salt';
        $stored->confirmation_token = 'c_token';
        $stored->email_confirmed_at = $confirmedAt;

        $this->identityDao->expects($this->once())->method('link');
        $this->metadataDao->expects($this->once())->method('set');
        $this->userDao->method('getByEmail')->willReturn($stored);
        $this->userDao->expects($this->once())->method('updateStruct')->with(new UserStruct(['uid' => 7, 'oauth_access_token' => 'encrypted:"token"']), [
            'fields' => ['oauth_access_token'],
        ]);
        $this->userDao->expects($daoAnswer === null ? $this->never() : $this->once())
            ->method('dropUnconfirmedPassword')->with(7)->willReturn($daoAnswer ?? false);

        $this->model()->signIn();

        $this->assertSame($dropped ? null : $pass, $stored->pass);
        $this->assertSame($dropped ? null : 'salt', $stored->salt);
        $this->assertSame($dropped ? null : 'c_token', $stored->confirmation_token);
    }

    #[Test]
    public function storesTheProfilePicture(): void
    {
        $this->remoteUser->picture = 'https://example.org/p.png';
        $this->userDao->expects($this->once())->method('getByEmail')->willReturn(self::storedUser(5, 'jane@example.org'));
        $this->identityDao->expects($this->once())->method('link');

        $written = [];
        $this->metadataDao->expects($this->exactly(2))->method('set')->willReturnCallback(
            function (int $uid, string $key, mixed $value) use (&$written) {
                $written[$key] = [$uid, $value];

                return new MetadataStruct();
            }
        );

        $this->model()->signIn();

        $this->assertSame(['google_picture' => [5, 'https://example.org/p.png'], 'oauth_provider' => [5, 'google']], $written);
    }
}
