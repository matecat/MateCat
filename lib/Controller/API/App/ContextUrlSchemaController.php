<?php

namespace Controller\API\App;

use Controller\Abstracts\JaguaController;
use Controller\API\Commons\Validators\LoginValidator;
use InvalidArgumentException;
use Matecat\Jagua\Response;
use RuntimeException;
use Utils\Registry\AppConfig;

class ContextUrlSchemaController extends JaguaController
{
    protected function registerValidators(): void
    {
        $this->appendValidator(new LoginValidator($this));
    }

    /**
     * @throws RuntimeException
     * @throws InvalidArgumentException
     */
    public function schema(): Response
    {
        $path = AppConfig::$ROOT . '/inc/validation/schema/segment_context_url.json';
        // Check readability first so a missing/unreadable schema throws cleanly instead of
        // emitting a file_get_contents() "failed to open stream" PHP warning.
        if (!is_readable($path) || ($schema = file_get_contents($path)) === false) {
            throw new RuntimeException('Failed to read segment_context_url.json schema');
        }

        return $this->response->json(json_decode($schema));
    }
}
