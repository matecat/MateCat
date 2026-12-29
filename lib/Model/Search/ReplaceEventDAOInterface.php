<?php

namespace Model\Search;

interface ReplaceEventDAOInterface
{

    /**
     * @return ReplaceEventStruct[]
     */
    public function getEvents(int $id_job, int $version): array;

    /**
     * @return int
     */
    public function save(ReplaceEventStruct $eventStruct): int;

    /**
     * @return void
     */
    public function setTtl(int $ttl): void;
}