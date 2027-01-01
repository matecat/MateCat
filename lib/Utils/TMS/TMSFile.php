<?php
/**
 * Created by PhpStorm.
 * @author hashashiyyin domenico@translated.net / ostico@gmail.com
 * Date: 02/05/23
 * Time: 17:58
 *
 */

namespace Utils\TMS;

use stdClass;

class TMSFile extends stdClass
{

    private string $file_path;
    private string $tm_key;
    private string $name;
    private int $position;
    private ?string $uuid = null;

    public function __construct(string $file_path, string $tm_key, string $name, int $position = 0)
    {
        $this->file_path = $file_path;
        $this->tm_key = $tm_key;
        $this->name = $name;
        $this->position = $position;
    }

    public function getFilePath(): string
    {
        return $this->file_path;
    }

    public function getTmKey(): string
    {
        return $this->tm_key;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getUuid(): ?string
    {
        return $this->uuid;
    }

    /**
     * @return $this
     */
    public function setUuid(string $uuid): TMSFile
    {
        $this->uuid = $uuid;

        return $this;
    }

}