<?php
/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 16/04/18
 * Time: 14.09
 *
 */

namespace Model\Search;

use Model\DataAccess\ShapelessConcreteStruct;
use stdClass;

class SearchQueryParamsStruct extends ShapelessConcreteStruct
{

    public ?string $key = null;

    /**
     * @var integer
     */
    public int $job;

    public string $password;

    public ?string $target = null;

    public ?string $source = null;

    public ?string $replacement = null;

    public ?string $status = null;

    public bool $isMatchCaseRequested;

    public bool $isExactMatchRequested;


    public ?stdClass $matchCase = null;

    public ?stdClass $exactMatch = null;

    public bool $includeLocked = true;
}