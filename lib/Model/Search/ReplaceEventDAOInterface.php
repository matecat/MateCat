<?php

namespace Model\Search;

interface ReplaceEventDAOInterface
{

    /**
     * @return ReplaceEventStruct[]
     */
    public function getEvents(int $id_job, int $version): array;

    public function save(ReplaceEventStruct $eventStruct): int;

    public function setTtl(int $ttl): void;
}