<?php

namespace Model\Search;

interface ReplaceEventIndexDaoInterface
{

    /**
     * @return int
     */
    public function getActualIndex(int $idJob): int;

    /**
     * @return int
     */
    public function save(int $id_job, int $version): int;

    /**
     * @return void
     */
    public function setTtl(int $ttl): void;
}