<?php

namespace Model\Users\Identity;

use Model\DataAccess\AbstractDaoSilentStruct;
use Model\DataAccess\IDaoStruct;

/**
 * An account at a login provider, linked to a Matecat user.
 */
class UserIdentityStruct extends AbstractDaoSilentStruct implements IDaoStruct
{

    public ?int $id = null;
    public int $uid;
    public string $provider;
    public string $issuer = '';
    public string $subject;
    public string $identity_key;
    public string $created_at;

}
