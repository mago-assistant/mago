<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Skills\Form\PageForm;

use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use MagoAssistant\Mago\Model\Form\PageContext;
use MagoAssistant\Mago\Service\Ai\ChatService;
use MagoAssistant\Mago\Service\Form\PageAccess;
use MagoAssistant\Mago\Service\Form\PageContextHolder;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * Returns the current values of named fields on the form open in the browser, including edits the
 * administrator has made but not yet saved. Field paths come from describe_form; an unknown path is
 * reported explicitly rather than silently returning an empty value, so the model never mistakes
 * "wrong path" for "field is blank".
 *
 * A value is never shortened without saying so: the model writes back the complete new value of a
 * field, so a text it does not know is incomplete loses its end on the page (#500).
 */
class ReadFieldsAction extends AbstractPageFormReadAction
{
    /* The share of the tool result limit the fields may fill; the rest is for the wrapper around them */
    private const RESULT_SHARE = 0.9;

    public function __construct(
        PageContextHolder $pageContextHolder,
        PageAccess $pageAccess,
        private readonly ConfigRepository $configRepository
    ) {
        parent::__construct($pageContextHolder, $pageAccess);
    }

    public function getName(): string
    {
        return 'read_fields';
    }

    public function getDescription(): string
    {
        return 'Get the current values of one or more named fields on the admin form currently '
            . 'open in the browser, identified by the paths returned from describe_form.';
    }

    public function getParameterSchema(): array
    {
        return [
            'field_paths' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'One or more field paths, as returned by describe_form, whose '
                    . 'current values to return.',
            ],
        ];
    }

    public function execute(array $params, int $adminUserId): array
    {
        $pageContext = $this->getPageContext();
        if ($pageContext === null) {
            return $this->noFormOpenResult();
        }

        $accessRefusal = $this->findPageAccessRefusal($pageContext);
        if ($accessRefusal !== null) {
            return $accessRefusal;
        }

        $requestedPaths = array_filter((array)($params['field_paths'] ?? []), 'is_string');
        if ($requestedPaths === []) {
            return ['error' => 'field_paths parameter is required'];
        }

        return [
            'namespace' => $pageContext->namespace,
            'fields' => $this->withinResultLimit(array_map(
                fn (string $path): array => $this->readField($pageContext, $path),
                array_values($requestedPaths)
            )),
        ];
    }

    /**
     * ChatService cuts a tool result that is over the configured limit at whatever byte that falls
     * on, halfway a value if need be. So a value that no longer fits is left out as a whole here,
     * and the model is told how to get it.
     *
     * @param array<int,array<string,mixed>> $fields
     * @return array<int,array<string,mixed>>
     */
    private function withinResultLimit(array $fields): array
    {
        $limit = (int)($this->configRepository->getMaxResponseTokens()
            * ChatService::BYTES_PER_TOKEN_ESTIMATE * self::RESULT_SHARE);
        $usedBytes = 0;
        $result = [];
        foreach ($fields as $field) {
            $bytes = $this->byteSize($field);
            if ($usedBytes + $bytes > $limit && isset($field['value'])) {
                $field = $this->withoutValue($field, $bytes > $limit);
                $bytes = $this->byteSize($field);
            }
            $usedBytes += $bytes;
            $result[] = $field;
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $field
     */
    private function byteSize(array $field): int
    {
        return strlen((string)json_encode($field, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    private function withoutValue(array $field, bool $isTooLongOnItsOwn): array
    {
        return [
            'path' => $field['path'],
            'label' => $field['label'],
            'found' => true,
            'truncated' => true,
            'message' => $isTooLongOnItsOwn
                ? 'This value is too long to read from the chat, so it is left out. Do not write to this field: '
                    . 'ask the administrator to edit it on the page.'
                : 'This value did not fit in this result, so it is left out. Read this field in a separate call '
                    . 'before you use or change it.',
        ];
    }

    /**
     * A hidden field answers exactly like an unknown path: describe_form never offers it, so its
     * path is not one the model can legitimately hold, and a distinct message would only confirm
     * the field exists. write_fields already refuses it; this closes the read side.
     *
     * @return array<string,mixed>
     */
    private function readField(PageContext $pageContext, string $path): array
    {
        $field = $this->findField($pageContext, $path);
        if ($field === null || ($field['hidden'] ?? false)) {
            return [
                'path' => $path,
                'found' => false,
                'message' => '"' . $path . '" is not a field on this form. Call describe_form to '
                    . 'see the available field paths.',
            ];
        }

        return [
            'path' => $field['path'],
            'label' => $field['label'],
            'value' => $field['value'],
            'found' => true,
        ] + $this->truncationNotice($field);
    }

    /**
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    private function truncationNotice(array $field): array
    {
        if (!($field['valueTruncated'] ?? false)) {
            return [];
        }

        return [
            'truncated' => true,
            'message' => 'This is only the beginning of the value: the field holds more text than the chat can '
                . 'read. write_fields refuses to change it. Ask the administrator to edit it on the page.',
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function findField(PageContext $pageContext, string $path): ?array
    {
        foreach ($pageContext->fields as $field) {
            if ($field['path'] === $path) {
                return $field;
            }
        }

        return null;
    }
    public function getFieldClassification(): array
    {
        // Values cross so the model can work with existing content (issue #114). Customer, address
        // and order forms never get here: FormPolicy denies them and the snapshot carries no fields.
        // A public value still passes the PII heuristic in PrivacyFilter::keep(), so an email, IBAN
        // or phone number on an allowed form is tokenised; a bare name has no signature and is the
        // documented residual risk.
        return [
            'namespace' => [PiiClass::PUBLIC],
            'found' => [PiiClass::PUBLIC],
            'fields' => [PiiClass::PUBLIC],
            'path' => [PiiClass::PUBLIC],
            'label' => [PiiClass::PUBLIC],
            'message' => [PiiClass::PUBLIC],
            'value' => [PiiClass::PUBLIC],
            'truncated' => [PiiClass::PUBLIC],
        ] + self::NO_FORM_CLASSIFICATION;
    }

}
