<?php

namespace Model\Search;

interface ReplaceEventIndexDaoInterface
{

    public function getActualIndex(int $idJob): int;

    public function save(int $id_job, int $version): int;

    public function setTtl(int $ttl): void;
}