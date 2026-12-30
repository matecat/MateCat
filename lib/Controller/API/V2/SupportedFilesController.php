<?php


namespace Controller\API\V2;


use Controller\Abstracts\JaguaController;
use InvalidArgumentException;
use Matecat\Jagua\Exceptions\LockedResponseException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Utils\Registry\AppConfig;

class SupportedFilesController extends JaguaController
{


    /**
     * @throws LockedResponseException
     * @throws ResponseAlreadySentException
     * @throws InvalidArgumentException
     */
    public function index(): void
    {
        $this->response->json(
            $this->getFileList()
        );
    }

    /**
     * @return array<string, list<list<array{ext: string, class: string}>>>
     */
    private function getFileList(): array
    {
        $ret = [];

        foreach (AppConfig::$SUPPORTED_FILE_TYPES as $key => $value) {
            $val = [];
            foreach ($value as $ext => $info) {
                $val[] = [
                    'ext' => $info['label'] ?? $ext,
                    'class' => $info['class']
                ];
            }

            $val = array_chunk($val, 1);
            $ret[$key] = $val;
        }

        return $ret;
    }
}