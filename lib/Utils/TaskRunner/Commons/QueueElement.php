<?php
/**
 * Created by PhpStorm.
 * @author domenico domenico@translated.net / ostico@gmail.com
 * Date: 23/12/15
 * Time: 12.32
 *
 */

namespace Utils\TaskRunner\Commons;

/**
 * Class QueueElement
 * @package TaskRunner\Commons
 */
class QueueElement extends AbstractElement
{

    /**
     * Worker class definition to be loaded by Executor
     */
    public string $classLoad;

    /**
     * Data needed to execute the work
     */
    public Params $params;

    /**
     * Number of times the element is re-queued
     */
    public int $reQueueNum = 0;

}