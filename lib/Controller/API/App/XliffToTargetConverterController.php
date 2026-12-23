<?php
/**
 * Created by PhpStorm.
 * @author Domenico Lupinetti (hashashiyyin) domenico@translated.net / ostico@gmail.com
 * Date: 16/05/25
 * Time: 19:18
 */

namespace Controller\API\App;

use Controller\Abstracts\AbstractDownloadController;
use Controller\Abstracts\JaguaController;
use JsonException;
use LogicException;
use Matecat\Jagua\Exceptions\ResponseAlreadySentException;
use Model\Conversion\Filters;
use Model\Conversion\MimeTypes\MimeTypes;
use RuntimeException;

class XliffToTargetConverterController extends JaguaController
{

    /**
     * @throws RuntimeException
     * @throws LogicException
     * @throws JsonException
     * @throws ResponseAlreadySentException
     */
    public function convert(): void
    {
        // A large xliff takes long to convert. Set here, not at file scope, so loading the class changes no limit
        set_time_limit(180);
        $file_path = $this->prepareUploadedXliff();

        $content = @file_get_contents($file_path);
        if ($content === false) {
            throw new RuntimeException('Unable to read uploaded xliff file: ' . $file_path);
        }

        $filters = $this->createFilters();
        $conversion = $filters->xliffToTarget([
            [
                'document_content' => $content
            ]
        ]);
        $conversion = $conversion[0];

        $error = false;
        $errorMessage = null;
        $outputContent = null;
        $filename = '';

        if ($conversion['successful'] === true) {
            $outputContent = json_encode([
                "fileName" => ($conversion['fileName'] ?? $conversion['filename']),
                "fileContent" => base64_encode($conversion['document_content']),
                "size" => filesize($file_path),
                "type" => (new MimeTypes())->guessMimeType($file_path),
                "message" => "File downloaded! Check your download folder"
            ], JSON_THROW_ON_ERROR);
            $filename = $conversion['fileName'];
        } else {
            $error = true;
            $errorMessage = $conversion['errorMessage'];
        }

        if ($error) {
            $this->response->code(500);

            if (empty($errorMessage)) {
                $this->response->body("(No error message provided)");
            } else {
                $this->response->body($errorMessage);
            }
        } else {
            $this->response->body($outputContent);
            $this->response->header("Content-Type", "application/force-download");
            $this->response->header("Content-Type", "application/octet-stream");
            $this->response->header("Content-Type", "application/download");
            // The name comes from the file the caller uploaded, by way of the filters service, so a
            // quote or a CR in it either closes the quoted value early or ends the header. Called
            // statically because this controller extends JaguaController directly and so does not
            // inherit the download hierarchy's copy of the sweep.
            $safeFilename = AbstractDownloadController::sanitizeContentDispositionFilename($filename);
            $this->response->header(
                'Content-Disposition',
                'attachment; filename="' . $safeFilename . '"'
            ); // enclose file name in double quotes in order to avoid duplicate header error. Reference https://github.com/prior/prawnto/pull/16
            $this->response->header('Content-Transfer-Encoding', 'binary');
            $this->response->header('Expires', "0");
            $this->response->header('Connection', "close");
        }

        $this->response->send();
    }

    /**
     * Moves the uploaded xliff to a `.xlf` path and returns it.
     *
     * Protected seam so the upload mechanics can be substituted in unit tests.
     *
     * @return string
     */
    protected function prepareUploadedXliff(): string
    {
        $xliff     = $this->request->files()->get('xliff');
        $file_path = $xliff['tmp_name'] . '.xlf';
        move_uploaded_file($xliff['tmp_name'], $file_path);

        return $file_path;
    }

    /**
     * Protected seam so the conversion engine can be substituted in unit tests.
     *
     * @return Filters
     */
    protected function createFilters(): Filters
    {
        return new Filters();
    }

}