<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Api\Tool;

/**
 * A tool can select a reason without providing text to the AI provider.
 *
 * @api
 */
enum ToolError: string
{
    case MissingStoreView = 'missing_store_view';
    case UnknownStoreView = 'unknown_store_view';
    case MissingSku = 'missing_sku';
    case UnknownSku = 'unknown_sku';
    case MissingArgument = 'missing_argument';
    case InvalidValue = 'invalid_value';
    case TooManySkus = 'too_many_skus';
    case InvalidId = 'invalid_id';
    case InvalidPeriod = 'invalid_period';
    case InvalidScope = 'invalid_scope';
    case NotFound = 'not_found';
    case UnknownField = 'unknown_field';
    case LockedField = 'locked_field';
    case StaleForm = 'stale_form';
    case AccessDenied = 'access_denied';
    case UnknownTool = 'unknown_tool';
    case InvalidCharacter = 'invalid_character';
    case AdminUrl = 'admin_url';
    case CustomerText = 'customer_text';
    case MaskedValue = 'masked_value';
    case ChangedCall = 'changed_call';
    /** The only reason that keeps the other fields of the result, so a tool can list what it did */
    case PartlyCompleted = 'partly_completed';

    /**
     * Keep the string error for callers that already check or display it.
     *
     * @return array{error:string,error_code:string}
     */
    public function result(): array
    {
        $message = match ($this) {
            self::MissingStoreView => 'Choose a store view.',
            self::UnknownStoreView => 'That store view does not exist or is disabled. Choose one of the store views '
                . 'listed under Stores > All Stores.',
            self::MissingSku => 'Provide the product SKU.',
            self::UnknownSku => 'At least one SKU matches no product, so nothing was changed. Look the products '
                . 'up with product_data search and use the SKUs it returns; never guess a SKU.',
            // Names no argument: the formatter keeps only this sentence, and an add-on writes its own schema
            self::MissingArgument => 'A required argument is missing, so nothing was changed. Check the tool\'s '
                . 'parameters and send the call again with every required argument.',
            self::InvalidValue => 'An argument has a value this tool does not accept, so nothing was changed. Check '
                . 'the allowed values in the tool\'s parameters and send the call again.',
            self::TooManySkus => 'Too many SKUs in one call. Split them over several calls.',
            self::InvalidId => 'Choose an available ID. Use the status action to list the options.',
            // The vocabulary of PeriodParser, so the model can correct the call itself
            self::InvalidPeriod => 'Choose a valid period: today, yesterday, 7days, 30days, this_month, last_month, '
                . 'this_year, last_year, all, a year (YYYY), a month (YYYY-MM), a day (YYYY-MM-DD) or a range '
                . '(YYYY-MM-DD:YYYY-MM-DD).',
            self::InvalidScope => 'Choose the default scope with ID 0, an existing website or an existing store view.',
            self::NotFound => 'No match was found. Check the ID, number, SKU or name and try again.',
            self::UnknownField => 'That field is not on this form. Use the describe_form action to see the '
                . 'available fields.',
            self::LockedField => 'That field cannot be changed from the chat. If the page allows it, edit it there.',
            self::StaleForm => 'That is no longer the form on screen. Use the describe_form action to get the current '
                . 'form before trying again.',
            self::AccessDenied => 'Access denied. Ask an administrator to check your permissions for this action.',
            self::UnknownTool => 'This tool is unavailable. Choose an available tool.',
            self::InvalidCharacter => 'An argument contains an invisible control character. Nothing was saved. '
                . 'Send the call again with the intended character written out.',
            self::AdminUrl => 'This action would write an admin URL into data. Ask the administrator to enter it '
                . 'directly on the form or in the request.',
            self::CustomerText => 'This action would copy text a customer wrote into store data. Ask the '
                . 'administrator to enter the text directly on the form or in the request.',
            self::MaskedValue => 'This action refers to a value that is masked for privacy. Ask the administrator '
                . 'to enter it directly on the form or in the request.',
            self::ChangedCall => 'What this action sends has changed since it was shown, so nothing was done. '
                . 'Propose the action again, so the admin can confirm what is sent now.',
            self::PartlyCompleted => 'This action stopped partway. The changes it had already made are still in place, '
                . 'so do not repeat them.',
        };

        return ['error' => $message, 'error_code' => $this->value];
    }
}
