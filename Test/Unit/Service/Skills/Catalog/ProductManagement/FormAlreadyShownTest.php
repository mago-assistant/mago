<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Skills\Catalog\ProductManagement;

use MagoAssistant\Mago\Service\Skills\Catalog\ProductManagement\FormAlreadyShown;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FormAlreadyShownTest extends TestCase
{
    #[Test]
    public function aFormAskedForTheSameSkuIsRemembered(): void
    {
        self::assertTrue($this->shown($this->history('ABC-1', '{"ask_fields":["price","qty"]}'), ' abc-1 '));
    }

    #[Test]
    public function anotherSkuStillGetsItsForm(): void
    {
        self::assertFalse($this->shown($this->history('ABC-1', '{"ask_fields":["price"]}'), 'XYZ-9'));
    }

    #[Test]
    public function aCallThatWasNotAnAskDoesNotCount(): void
    {
        self::assertFalse($this->shown($this->history('ABC-1', '{"product_id":5}'), 'ABC-1'));
    }

    #[Test]
    public function aCallWithoutAnyHistoryOrSkuDoesNotCount(): void
    {
        self::assertFalse($this->shown([], 'ABC-1'));
        self::assertFalse($this->shown($this->history('ABC-1', '{"ask_fields":["price"]}'), ''));
    }

    #[Test]
    public function aFormShownInTheTurnBeingAnsweredDoesNotCount(): void
    {
        $messages = $this->history('ABC-1', '{"ask_fields":["price"]}');
        array_pop($messages);

        self::assertFalse($this->shown($messages, 'ABC-1'));
    }

    #[Test]
    public function aFormShownAfterTheGivenTurnStartDoesNotCountEvenBehindANudge(): void
    {
        $messages = $this->history('ABC-1', '{"ask_fields":["price"]}');
        $messages[3] = ['role' => 'user', 'content' => 'Your previous reply was empty.'];

        self::assertFalse((new FormAlreadyShown())->forSku($messages, 'ABC-1', 0));
        self::assertTrue((new FormAlreadyShown())->forSku($messages, 'ABC-1', 3));
    }

    #[Test]
    public function aProductCreatedSinceTheFormStartsOverForTheSameSku(): void
    {
        $messages = $this->history('ABC-1', '{"ask_fields":["price"]}');
        array_pop($messages);
        array_push(
            $messages,
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 't2', 'name' => 'product_management', 'input' => ['action' => 'create_product', 'sku' => 'ABC-1']],
            ]],
            ['role' => 'tool', 'tool_call_id' => 't2', 'content' => '{"created":true,"product_id":7}'],
            ['role' => 'user', 'content' => 'and another one']
        );

        self::assertFalse($this->shown($messages, 'ABC-1'));
    }

    #[Test]
    public function aSkippedCardDoesNotStartOverTheForm(): void
    {
        $messages = $this->history('ABC-1', '{"ask_fields":["price"]}');
        array_pop($messages);
        array_push(
            $messages,
            ['role' => 'user', 'content' => 'price 5'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 't2', 'name' => 'product_management', 'input' => ['action' => 'create_product', 'sku' => 'ABC-1']],
            ]],
            ['role' => 'tool', 'tool_call_id' => 't2', 'content' => '{"skipped":true,"reason":"superseded"}'],
            ['role' => 'user', 'content' => 'make the price 6 instead']
        );

        self::assertTrue($this->shown($messages, 'ABC-1'));
    }

    #[Test]
    public function aSkuThatExistsAfterTheAnsweredFormKeepsTheFormAnsweredForTheNextSku(): void
    {
        $messages = $this->afterAnsweredForm('{"not_created":true,"sku_exists":true}', true);

        self::assertTrue($this->shown($messages, 'ABC-2', 'Mug'));
    }

    #[Test]
    public function aNewProductAfterTheCarriedOverSkuGetsItsOwnForm(): void
    {
        $messages = $this->afterAnsweredForm('{"not_created":true,"sku_exists":true}', true);
        array_pop($messages);
        array_push(
            $messages,
            ['role' => 'user', 'content' => 'use ABC-2'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 't3', 'name' => 'product_management', 'input' => [
                    'action' => 'create_product', 'sku' => 'ABC-2', 'name' => 'Mug', 'details_asked' => true,
                ]],
            ]],
            ['role' => 'tool', 'tool_call_id' => 't3', 'content' => '{"success":true,"sku":"ABC-2"}'],
            ['role' => 'user', 'content' => 'create a plate, sku PLT-1, price 10']
        );

        self::assertFalse($this->shown($messages, 'PLT-1', 'Plate'));
    }

    #[Test]
    public function aDifferentProductAfterAnExistingSkuGetsItsOwnForm(): void
    {
        $messages = $this->afterAnsweredForm('{"not_created":true,"sku_exists":true}', true);

        self::assertFalse($this->shown($messages, 'PLT-1', 'Plate'));
        self::assertFalse($this->shown($messages, 'PLT-1'));
    }

    #[Test]
    public function aRefusalThatIsNotAnExistingSkuDoesNotCarryOverToAnotherSku(): void
    {
        self::assertFalse($this->shown($this->afterAnsweredForm('{"not_created":true,"similar_products":[]}', true), 'ABC-2', 'Mug'));
        self::assertFalse($this->shown($this->afterAnsweredForm('{"not_created":true,"sku_exists":true}', false), 'ABC-2', 'Mug'));
    }

    #[Test]
    public function aProductCreatedForAnotherSkuLeavesTheFormOfThisSkuAlone(): void
    {
        $messages = $this->history('ABC-1', '{"ask_fields":["price"]}');
        array_pop($messages);
        array_push(
            $messages,
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 't2', 'name' => 'product_management', 'input' => ['action' => 'create_product', 'sku' => 'XYZ-9']],
            ]],
            ['role' => 'tool', 'tool_call_id' => 't2', 'content' => '{"success":true,"sku":"XYZ-9"}'],
            ['role' => 'user', 'content' => 'now ABC-1 with a price']
        );

        self::assertTrue($this->shown($messages, 'ABC-1'));
    }

    #[Test]
    public function aCallWithoutAnIdIsNeverMatchedToAResultWithout(): void
    {
        $messages = [
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['name' => 'product_management', 'input' => ['action' => 'create_product', 'sku' => 'ABC-1']],
            ]],
            ['role' => 'tool', 'content' => '{"ask_fields":["price"]}'],
            ['role' => 'user', 'content' => 'price 5'],
        ];

        self::assertFalse($this->shown($messages, 'ABC-1'));
    }

    /**
     * The form for ABC-1, the answer, a create call with the given result, then a new message
     *
     * @return array<int, array<string, mixed>>
     */
    private function afterAnsweredForm(string $result, bool $detailsAsked): array
    {
        $messages = $this->history('ABC-1', '{"ask_fields":["price"]}');
        array_pop($messages);
        array_push(
            $messages,
            ['role' => 'user', 'content' => 'price 5'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 't2', 'name' => 'product_management', 'input' => [
                    'action' => 'create_product', 'sku' => 'ABC-1', 'name' => 'Mug', 'details_asked' => $detailsAsked,
                ]],
            ]],
            ['role' => 'tool', 'tool_call_id' => 't2', 'content' => $result],
            ['role' => 'user', 'content' => 'use ABC-2']
        );

        return $messages;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    private function shown(array $messages, string $sku, string $name = ''): bool
    {
        $turnStart = 0;
        foreach ($messages as $index => $message) {
            if (($message['role'] ?? '') === 'user') {
                $turnStart = $index;
            }
        }

        return (new FormAlreadyShown())->forSku($messages, $sku, $turnStart, $name);
    }

    /**
     * The shown form, then the user's answer
     *
     * @return array<int, array<string, mixed>>
     */
    private function history(string $sku, string $result): array
    {
        return [
            ['role' => 'user', 'content' => 'create a product'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [
                ['id' => 't1', 'name' => 'product_management', 'input' => ['action' => 'create_product', 'sku' => $sku]],
            ]],
            ['role' => 'tool', 'tool_call_id' => 't1', 'content' => $result],
            ['role' => 'user', 'content' => 'price 5'],
        ];
    }
}
