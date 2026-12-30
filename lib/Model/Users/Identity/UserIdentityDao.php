<?php

namespace Model\Users\Identity;

use Exception;
use Model\ConnectedServices\Oauth\ProviderUser;
use Model\DataAccess\AbstractDao;
use PDO;
use PDOException;
use Utils\Tools\Utils;

class UserIdentityDao extends AbstractDao
{

    const string TABLE = 'user_identities';
    const string STRUCT_TYPE = UserIdentityStruct::class;

    /** @var list<string> */
    protected static array $primary_keys = ['id'];
    /** @var list<string> */
    protected static array $auto_increment_field = ['id'];

    /**
     * The unique address of a provider account. A digest rather than the three columns, because
     * provider ids can be case-sensitive and a column comparison may not be.
     */
    public static function identityKey(ProviderUser $remoteUser): string
    {
        return hash('sha256', implode("\n", [$remoteUser->provider, $remoteUser->issuer, $remoteUser->subject]));
    }

    /**
     * @throws PDOException
     */
    public function findByRemoteUser(ProviderUser $remoteUser): ?UserIdentityStruct
    {
        $stmt = $this->database->getConnection()->prepare('SELECT * FROM user_identities WHERE identity_key = :identity_key');
        $stmt->setFetchMode(PDO::FETCH_CLASS, UserIdentityStruct::class);
        $stmt->execute(['identity_key' => self::identityKey($remoteUser)]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Links a provider account to a user. An existing link is moved only when its user no longer
     * exists. The database checks it while writing, because another login may have linked the account
     * after the caller looked.
     *
     * @throws Exception
     */
    public function link(ProviderUser $remoteUser, int $uid): void
    {
        $identity = new UserIdentityStruct();
        $identity->uid = $uid;
        $identity->provider = $remoteUser->provider;
        $identity->issuer = $remoteUser->issuer;
        $identity->subject = $remoteUser->subject;
        $identity->identity_key = self::identityKey($remoteUser);
        $identity->created_at = Utils::mysqlTimestamp(time());

        // On a duplicate this changes nothing: the key is written over itself.
        $this->insertStruct($identity, ['on_duplicate_update' => ['identity_key' => 'value']]);

        $this->database->getConnection()->prepare(
            'UPDATE user_identities LEFT JOIN users ON users.uid = user_identities.uid
             SET user_identities.uid = :uid
             WHERE user_identities.identity_key = :identity_key AND users.uid IS NULL'
        )->execute(['uid' => $uid, 'identity_key' => $identity->identity_key]);
    }

    /**
     * @throws PDOException
     */
    public function deleteByUid(int $uid): void
    {
        $this->database->getConnection()
            ->prepare('DELETE FROM user_identities WHERE uid = ?')
            ->execute([$uid]);
    }

}
