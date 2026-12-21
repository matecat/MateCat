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

class TranslatedConfirmationStruct extends ConfirmationStruct implements IDaoStruct
{

    const string VENDOR_NAME = 'Translated';
    const int    VENDOR_ID = 1; //Hardcoded, this value would be stored in a database table to avoid implementation collisions, but for now there are no other providers

    // the orders of the customer on translated.com: it has no page of a single order
    const string REVIEW_ORDER_LINK = "https://ots.translated.com/ots";

}