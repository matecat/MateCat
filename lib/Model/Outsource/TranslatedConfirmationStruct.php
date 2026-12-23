<?php
/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 14/03/17
 * Time: 17.13
 *
 */

namespace Model\Outsource;

use Model\DataAccess\IDaoStruct;
use Utils\Registry\AppConfig;

class TranslatedConfirmationStruct extends ConfirmationStruct implements IDaoStruct
{

    const string VENDOR_NAME = 'Translated';
    const int    VENDOR_ID = 1; //Hardcoded, this value would be stored in a database table to avoid implementation collisions, but for now there are no other providers

    /**
     * The orders of the customer on translated.com of this environment, filtered on the project of the order
     */
    public static function reviewOrderLink(int|string|null $quotePid): string
    {
        return AppConfig::$TRANSLATED_OTS_URL . '?pid=' . $quotePid;
    }

    public function getReviewOrderLink(): string
    {
        return self::reviewOrderLink($this->quote_pid);
    }

}