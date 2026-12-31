<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Chat;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use MagoAssistant\Mago\Model\Config\JobsConfig;
use MagoAssistant\Mago\Service\DataFile\CsvParser;
use MagoAssistant\Mago\Service\DataFile\DataFileException;
use MagoAssistant\Mago\Service\DataFile\DataFileRepositoryInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;

/**
 * Takes a CSV the admin attaches in the chat and keeps it for this admin. The answer is the short
 * reference the panel puts in the message; the file itself never goes to the AI provider, a bulk
 * update reads it in PHP. What the AI does see: the file name, the column names, the row count, the
 * values of the preview's sample products (at most 5) and the file's SKUs that are not in the catalog
 * (at most 10). Multipart POST with the form key, so Magento's own key check applies.
 */
class UploadData extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::assistant_write';

    private const FIELD = 'data_file';
    private const ALLOWED_EXTENSIONS = ['csv', 'tsv', 'txt'];

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly JobsConfig $jobsConfig,
        private readonly CsvParser $csvParser,
        private readonly DataFileRepositoryInterface $dataFiles,
        private readonly ErrorReporter $errorReporter
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $result = $this->jsonFactory->create();

        try {
            if (!$this->jobsConfig->isEnabled()) {
                throw DataFileException::because('Data files are used by background jobs, which are switched off.');
            }

            $file = $this->uploadedFile();
            $parsed = $this->csvParser->parse($this->contents($file['tmp_name']));
            $dataFile = $this->dataFiles->save(
                (int)$this->_auth->getUser()->getId(),
                basename($file['name']),
                $parsed['columns'],
                $parsed['rows']
            );

            return $result->setData([
                'file_id' => $dataFile->id,
                'reference' => $dataFile->reference(),
                'summary' => (string)(count($dataFile->rows) === 1 ? __('1 row · columns: %2',
                    count($dataFile->rows),
                    implode(', ', $dataFile->columns)) : __('%1 rows · columns: %2',
                    count($dataFile->rows),
                    implode(', ', $dataFile->columns))),
            ]);
        } catch (DataFileException $exception) {
            return $result->setData(['error' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            return $result->setData(['error' => $this->errorReporter->report('UploadData Controller', $exception)]);
        }
    }

    /**
     * @return array{name: string, tmp_name: string}
     * @throws DataFileException
     */
    private function uploadedFile(): array
    {
        $file = $this->getRequest()->getFiles(self::FIELD);
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            throw DataFileException::because('No file was received.');
        }

        $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw DataFileException::because('Only CSV files can be attached. Save the spreadsheet as CSV first.');
        }

        return ['name' => (string)$file['name'], 'tmp_name' => (string)$file['tmp_name']];
    }

    /**
     * @throws DataFileException
     */
    private function contents(string $path): string
    {
        if ((int)filesize($path) > CsvParser::MAX_BYTES) {
            throw DataFileException::because(sprintf('The file is larger than %d MB.', CsvParser::MAX_BYTES / 1024 / 1024));
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw DataFileException::because('The file could not be read.');
        }

        return $contents;
    }
}
