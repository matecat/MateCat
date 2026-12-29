<?php

namespace Model\ConnectedServices\Oauth;

use Exception;

/**
 * The provider authenticated the user but did not say which of its accounts they are, so nobody can
 * be signed in.
 */
class UnidentifiedAccountException extends Exception
{

    public function __construct(string $message)
    {
        parent::__construct($message, 403);
    }

}
