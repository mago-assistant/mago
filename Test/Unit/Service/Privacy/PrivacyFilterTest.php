<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Privacy;

use MagoAssistant\Mago\Api\Tool\ToolError;
use MagoAssistant\Mago\Api\Tool\ToolErrorException;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiClass;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Skills\System\CronStatus\HealthCheckAction;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\PrivacyFixture;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Issue #97: the legal preference is not-sending over masking. Direct identifiers are stripped
 * (never sent); only bare linkable ids are tokenised so the assistant can refer to a row across
 * turns; undeclared is never public. This proves that on the real output shapes of the PII-carrying
 * tools, with the classification maps the filter now receives from the tools themselves.
 */
class PrivacyFilterTest extends TestCase
{
    private const LOOKUP_CUSTOMER_CLASSES = [
        'entity_id' => [PiiClass::TOKENISE, 'customer'],
        'name' => [PiiClass::STRIP],
        'email' => [PiiClass::STRIP],
        'telephone' => [PiiClass::STRIP],
        'country' => [PiiClass::PUBLIC],
        'city' => [PiiClass::PUBLIC],
        'registered' => [PiiClass::PUBLIC],
    ];

    private const LOOKUP_ORDER_CLASSES = [
        'entity_id' => [PiiClass::TOKENISE, 'order'],
        'order_number' => [PiiClass::TOKENISE, 'order'],
        'total' => [PiiClass::PUBLIC],
        'status' => [PiiClass::PUBLIC],
        'customer' => [PiiClass::STRIP],
        'email' => [PiiClass::STRIP],
        'date' => [PiiClass::PUBLIC],
        'sku' => [PiiClass::PUBLIC],
        'name' => [PiiClass::PUBLIC],
        'qty' => [PiiClass::PUBLIC],
        'price' => [PiiClass::PUBLIC],
        'row_total' => [PiiClass::PUBLIC],
    ];

    private const REVIEW_LIST_CLASSES = [
        'review_id' => [PiiClass::TOKENISE, 'review'],
        'title' => [PiiClass::STRIP],
        'nickname' => [PiiClass::STRIP],
        'detail' => [PiiClass::STRIP],
        'product_id' => [PiiClass::PUBLIC],
        'created_at' => [PiiClass::PUBLIC],
        'total' => [PiiClass::PUBLIC],
    ];

    private const WILDCARD_PUBLIC = [PiiClass::ANY => [PiiClass::PUBLIC]];

    private const LOOKUP_CUSTOMER_RESULT = [
        'results' => [
            [
                'entity_id' => 42,
                'name' => 'Jan Jansen',
                'email' => 'jan@example.com',
                'country' => 'NL',
                'city' => 'Amsterdam',
                'telephone' => '0612345678',
                'registered' => '2026-01-05 10:00:00',
                'admin_url' => 'https://shop.test/admin/customer/index/edit/id/42/key/abc123secret/',
            ],
        ],
    ];

    private const LOOKUP_ORDER_RESULT = [
        'order' => [
            'entity_id' => 7,
            'order_number' => '000000549',
            'total' => 149.95,
            'status' => 'processing',
            'customer' => 'Jan Jansen',
            'email' => 'jan@example.com',
            'items' => [
                ['sku' => 'ABC-1', 'name' => 'Helmet', 'qty' => 1, 'price' => 149.95, 'row_total' => 149.95],
            ],
            'date' => '2026-01-06 09:00:00',
            'admin_url' => 'https://shop.test/admin/sales/order/view/order_id/7/key/deadbeef/',
        ],
    ];

    private function filter(?ConversationVault $vault = null): PrivacyFilter
    {
        return PrivacyFixture::filter($vault);
    }

    #[Test]
    public function itStripsDirectIdentifiersOfACustomerLookup(): void
    {
        $record = $this->filter()->filter(self::LOOKUP_CUSTOMER_CLASSES, self::LOOKUP_CUSTOMER_RESULT)['results'][0];

        self::assertArrayNotHasKey('name', $record);
        self::assertArrayNotHasKey('email', $record);
        self::assertArrayNotHasKey('telephone', $record);
        self::assertArrayNotHasKey('admin_url', $record);
    }

    #[Test]
    public function itLeavesNoRawIdentifierInThePayloadTheLlmSees(): void
    {
        $json = (string)json_encode($this->filter()->filter(self::LOOKUP_CUSTOMER_CLASSES, self::LOOKUP_CUSTOMER_RESULT));

        self::assertStringNotContainsString('Jan Jansen', $json);
        self::assertStringNotContainsString('jan@example.com', $json);
        self::assertStringNotContainsString('0612345678', $json);
        self::assertStringNotContainsString('abc123secret', $json);
    }

    #[Test]
    public function itTokenisesOnlyTheBareCustomerIdSoTheAssistantCanStillReferToTheRow(): void
    {
        $record = $this->filter()->filter(self::LOOKUP_CUSTOMER_CLASSES, self::LOOKUP_CUSTOMER_RESULT)['results'][0];

        self::assertSame('mago://customer_1', $record['entity_id']);
    }

    #[Test]
    public function itKeepsCoarsePublicFieldsSoQueriesLikeCityStillWork(): void
    {
        $record = $this->filter()->filter(self::LOOKUP_CUSTOMER_CLASSES, self::LOOKUP_CUSTOMER_RESULT)['results'][0];

        self::assertSame('Amsterdam', $record['city']);
        self::assertSame('NL', $record['country']);
        self::assertSame('2026-01-05 10:00:00', $record['registered']);
    }

    #[Test]
    public function itStripsOrderCustomerNameAndEmailButKeepsProductLinesAndTokenisesTheOrderId(): void
    {
        $order = $this->filter()->filter(self::LOOKUP_ORDER_CLASSES, self::LOOKUP_ORDER_RESULT)['order'];

        self::assertArrayNotHasKey('customer', $order);
        self::assertArrayNotHasKey('email', $order);
        self::assertSame('mago://order_1', $order['entity_id']);
        self::assertSame('mago://order_2', $order['order_number']);
        self::assertSame('processing', $order['status']);
        self::assertSame('Helmet', $order['items'][0]['name']); // product data is not customer PII
    }

    #[Test]
    public function theSameIdAlwaysGetsTheSameTokenWithinTheConversation(): void
    {
        $vault = new ConversationVault();
        $filter = $this->filter($vault);

        $first = $filter->filter(self::LOOKUP_CUSTOMER_CLASSES, self::LOOKUP_CUSTOMER_RESULT)['results'][0]['entity_id'];
        $second = $filter->filter(self::LOOKUP_CUSTOMER_CLASSES, self::LOOKUP_CUSTOMER_RESULT)['results'][0]['entity_id'];

        self::assertSame($first, $second);
    }

    #[Test]
    public function itStripsReviewFreeTextAndNicknameNeverMasksThem(): void
    {
        $result = $this->filter()->filter(self::REVIEW_LIST_CLASSES, [
            'pending_reviews' => [
                ['review_id' => 5, 'title' => 'Great', 'nickname' => 'Jan', 'detail' => 'Call me on 0612345678', 'product_id' => 3, 'created_at' => '2026-01-01', 'admin_url' => 'x'],
            ],
            'total' => 1,
        ]);
        $review = $result['pending_reviews'][0];

        self::assertArrayNotHasKey('nickname', $review);
        self::assertArrayNotHasKey('title', $review);
        self::assertArrayNotHasKey('detail', $review);
        self::assertSame('mago://review_1', $review['review_id']);
        self::assertSame(3, $review['product_id']);
        self::assertStringNotContainsString('0612345678', (string)json_encode($result));
    }

    #[Test]
    public function aWildcardPublicToolPassesThroughUnchanged(): void
    {
        $aggregate = ['revenue' => 12345.67, 'order_count' => 88, 'top_products' => [['sku' => 'ABC-1', 'units' => 40]]];

        self::assertSame($aggregate, $this->filter()->filter(self::WILDCARD_PUBLIC, $aggregate));
    }

    #[Test]
    public function itReplacesALegacyErrorIncludingAnyPublicFieldsBesideIt(): void
    {
        $result = $this->filter()->filter(self::WILDCARD_PUBLIC, [
            'error' => 'Order not found: 000000549',
            'message' => 'Diagnostic marker',
            'error_code' => 'unrecognized',
            'reference' => '12345678',
        ]);

        self::assertSame(['error'], array_keys($result));
        self::assertMatchesRegularExpression('/^The tool failed\..*Reference: [0-9a-f]{8}$/', $result['error']);
        self::assertStringNotContainsString('000000549', $result['error']);
    }

    #[Test]
    public function aRefusalTheModelCanCorrectReachesItAsMagosSentenceWithoutTheSubmittedValue(): void
    {
        $result = $this->filter()->filter(self::WILDCARD_PUBLIC, [
            'error' => 'Unknown SKU: GHOST-1. Look the products up with product_data.search; never guess a SKU.',
            'error_code' => ToolError::UnknownSku->value,
        ]);

        self::assertSame(ToolError::UnknownSku->result(), $result);
        self::assertStringNotContainsString('GHOST-1', $result['error']);
        self::assertStringContainsString('nothing was changed', ToolError::MissingArgument->result()['error']);
        self::assertStringContainsString('nothing was changed', ToolError::InvalidValue->result()['error']);
    }

    #[Test]
    public function aPartlyCompletedWriteKeepsWhatItDidUnderTheFieldRules(): void
    {
        $log = new FakeLogger();
        $classes = [
            'deleted' => [PiiClass::PUBLIC],
            'customer_id' => [PiiClass::TOKENISE, 'customer'],
            'reviewer' => [PiiClass::STRIP],
        ];

        $result = PrivacyFixture::filter(log: $log)->filter($classes, [
            'error' => 'DIAGNOSTIC_MARKER',
            'error_code' => ToolError::PartlyCompleted->value,
            'deleted' => ['8 MP', '12 MP'],
            'customer_id' => 660,
            'reviewer' => 'Jan',
            'undeclared' => 'DIAGNOSTIC_MARKER',
        ], 'layered_navigation delete_options');

        self::assertSame(['error', 'error_code', 'deleted', 'customer_id'], array_keys($result));
        self::assertSame(['8 MP', '12 MP'], $result['deleted']);
        self::assertSame('mago://customer_1', $result['customer_id']);
        self::assertSame(
            1,
            preg_match('/^This action stopped partway\..* Reference: ([0-9a-f]{8})$/', $result['error'], $matches)
        );
        self::assertCount(1, $log->getMessages());
        self::assertStringContainsString('Tool Error layered_navigation delete_options', $log->getMessages()[0]);
        self::assertStringContainsString('[' . $matches[1] . '] DIAGNOSTIC_MARKER', $log->getMessages()[0]);
    }

    #[Test]
    public function aPartlyCompletedWriteIsReplayedAsStoredWithoutAnotherLogEntry(): void
    {
        $log = new FakeLogger();
        $filter = PrivacyFixture::filter(log: $log);
        $stored = (string)json_encode($filter->filter(self::WILDCARD_PUBLIC, [
            'error' => 'DIAGNOSTIC_MARKER',
            'error_code' => ToolError::PartlyCompleted->value,
            'deleted' => ['8 MP'],
            'rows' => [['sku' => 'ABC']],
        ]));

        self::assertSame($stored, $filter->storedResult($stored));
        $error = json_decode($stored, true)['error'];
        self::assertSame($error, $filter->storedStatus($error));
        self::assertCount(1, $log->getMessages());

        $damaged = json_decode($filter->storedResult((string)json_encode([
            'error' => 'DIAGNOSTIC_MARKER',
            'error_code' => ToolError::PartlyCompleted->value,
            'rows' => [['error' => 'DIAGNOSTIC_MARKER']],
        ])), true);
        self::assertSame(ToolError::PartlyCompleted->result()['error'], $damaged['error']);
        self::assertStringNotContainsString('DIAGNOSTIC_MARKER', (string)json_encode($damaged));
    }

    #[Test]
    public function theVerifierReportsAnUndeclaredFieldOfAPartlyCompletedWrite(): void
    {
        $result = ['error' => 'x', 'error_code' => ToolError::PartlyCompleted->value, 'deleted' => ['8 MP'], 'left' => 2];
        $classes = ['deleted' => [PiiClass::PUBLIC]];

        self::assertSame(['left'], $this->filter()->findUndeclaredPaths($classes, $result));
        self::assertSame([], $this->filter()->findUndeclaredPaths($classes, ['error' => 'x', 'left' => 2]));
    }

    /**
     * A conversation from before the failure format is filtered again on every request
     */
    #[Test]
    public function aLegacyFailureKeepsItsReferenceAcrossRequests(): void
    {
        $log = new FakeLogger();
        $stored = (string)json_encode(['error' => 'DIAGNOSTIC_MARKER', 'detail' => 'DIAGNOSTIC_MARKER']);
        $first = PrivacyFixture::filter(log: $log);
        $result = $first->storedResult($stored);

        self::assertSame(json_decode($result, true)['error'], $first->storedStatus('DIAGNOSTIC_MARKER'));
        self::assertCount(1, $log->getMessages(), 'the result and its status line are one failure');
        self::assertSame($result, PrivacyFixture::filter()->storedResult($stored));
        self::assertNotSame($result, PrivacyFixture::filter()->storedResult('{"error":"Another failure"}'));
        self::assertStringNotContainsString(
            substr(hash('sha256', 'DIAGNOSTIC_MARKER'), 0, 8),
            $result,
            'an unkeyed hash would confirm a guess at the text'
        );
    }

    #[Test]
    public function itKeepsTheErrorEnvelopeOfAToolThatDeclaresNothing(): void
    {
        $result = $this->filter()->filter([], ['error' => 'Tool blew up']);

        self::assertStringContainsString('Reference: ', $result['error']);
        self::assertStringNotContainsString('Tool blew up', $result['error']);
    }

    #[Test]
    public function anExceptionThatNamesAReasonKeepsItWithoutALogEntry(): void
    {
        $log = new FakeLogger();

        $result = PrivacyFixture::filter(log: $log)->filter([], [
            'error' => new ToolErrorException(ToolError::InvalidPeriod),
        ]);

        self::assertSame(ToolError::InvalidPeriod->result(), $result);
        self::assertSame([], $log->getMessages());
    }

    #[Test]
    public function theCronHealthReportStillIncludesItsNumericErrorCountOnReplay(): void
    {
        $action = (new \ReflectionClass(HealthCheckAction::class))->newInstanceWithoutConstructor();
        $result = ['last_24h' => ['success' => 80, 'error' => 3]];
        $filter = $this->filter();

        self::assertSame($result, $filter->filter($action->getFieldClassification(), $result));
        self::assertSame(json_encode($result), $filter->storedResult((string)json_encode($result)));
    }

    #[Test]
    public function neitherANestedErrorNorANonScalarErrorCanBypassTheFilter(): void
    {
        $result = $this->filter()->filter(self::WILDCARD_PUBLIC, [
            'items' => [['sku' => 'ABC'], ['error' => ['message' => 'DIAGNOSTIC_MARKER']]],
        ]);

        self::assertSame(['sku' => 'ABC'], $result['items'][0]);
        self::assertStringContainsString('Reference: ', $result['items'][1]['error']);
        self::assertStringNotContainsString('DIAGNOSTIC_MARKER', (string)json_encode($result));
    }

    #[Test]
    public function aUrlTokenSurvivesBeingWrittenIntoAMarkdownLink(): void
    {
        $vault = new ConversationVault();
        $url = 'https://shop.test/admin/sales/order/view/order_id/660/key/abc123secret/';
        $token = $vault->tokenise($url, 'url');

        // The model writes the token into the target half of a markdown link. A bracketed token
        // loses its brackets there, because "[" already means the link text, and the swap back
        // then matches nothing.
        self::assertSame(
            '[order hier bekijken](' . $url . ')',
            $vault->rehydrate('[order hier bekijken](' . $token . ')')
        );
    }

    #[Test]
    public function itMasksAdminUrlEvenFromAWildcardPublicTool(): void
    {
        $vault = new ConversationVault();
        $url = 'https://shop.test/admin/customer/index/key/abc123secret/';

        $result = $this->filter($vault)->filter(self::WILDCARD_PUBLIC, [
            'label' => 'Customer grid',
            'admin_url' => $url,
        ]);

        // A wildcard-public tool must not be able to make the secret key public by accident. It used
        // to be dropped here; it is masked now, so the panel can still hand the admin a link that
        // opens, but what crosses is the token and never the key.
        self::assertStringNotContainsString('abc123secret', (string)json_encode($result));
        self::assertMatchesRegularExpression('#^mago://url_\d+$#', $result['admin_url']);
        self::assertSame($url, $vault->rehydrate($result['admin_url']));
        self::assertSame('Customer grid', $result['label']);
    }

    #[Test]
    public function itTokenisesTheCustomerIdAndKeepsThePeriodOnCustomerOrders(): void
    {
        $result = $this->filter()->filter([
            'customer_id' => [PiiClass::TOKENISE, 'customer'],
            'period' => [PiiClass::PUBLIC],
            'total_orders' => [PiiClass::PUBLIC],
            'entity_id' => [PiiClass::TOKENISE, 'order'],
            'order_number' => [PiiClass::TOKENISE, 'order'],
            'total' => [PiiClass::PUBLIC],
            'status' => [PiiClass::PUBLIC],
            'items' => [PiiClass::PUBLIC],
            'date' => [PiiClass::PUBLIC],
        ], [
            'customer_id' => 42,
            'period' => '30days',
            'total_orders' => 2,
            'orders' => [['entity_id' => 7, 'order_number' => '000000549', 'total' => 10.0, 'status' => 'x', 'items' => 1, 'date' => 'd']],
        ]);

        self::assertSame('mago://customer_1', $result['customer_id']);
        self::assertSame('30days', $result['period']);
        self::assertSame(2, $result['total_orders']);
        self::assertSame('mago://order_1', $result['orders'][0]['entity_id']);
    }

    #[Test]
    public function itReScrubsARehydratedIdentifierEchoedBackInAPublicField(): void
    {
        // search_orders echoes the query verbatim (classified PUBLIC); a rehydrated email used as
        // the query must not cross to the LLM raw.
        $result = $this->filter()->filter([
            'query' => [PiiClass::PUBLIC],
            'results_count' => [PiiClass::PUBLIC],
        ], [
            'query' => 'jan@example.com',
            'results_count' => 0,
            'orders' => [],
        ]);

        self::assertSame('mago://email_1', $result['query']);
        self::assertStringNotContainsString('jan@example.com', (string)json_encode($result));
    }

    #[Test]
    public function itReScrubsARehydratedIdentifierEchoedBackInTheMessageEnvelope(): void
    {
        $result = $this->filter()->filter(self::LOOKUP_CUSTOMER_CLASSES, [
            'results' => [],
            'message' => 'No customers found matching "jan@example.com"',
        ]);

        self::assertStringNotContainsString('jan@example.com', (string)json_encode($result));
    }

    #[Test]
    public function anExplicitStripKeyIsDroppedEvenWhenItsValueIsANestedArray(): void
    {
        // lookup_order classifies "customer" STRIP; a shape that nests it must not leak the leaves.
        $result = $this->filter()->filter(self::LOOKUP_ORDER_CLASSES, [
            'order' => [
                'entity_id' => 7,
                'customer' => ['name' => 'Jan Jansen', 'email' => 'jan@example.com'],
            ],
        ]);

        self::assertArrayNotHasKey('customer', $result['order']);
        self::assertStringNotContainsString('Jan Jansen', (string)json_encode($result));
    }

    #[Test]
    public function itDefangsAForgedTokenPlantedInWildcardPublicToolOutput(): void
    {
        $result = $this->filter()->filter(self::WILDCARD_PUBLIC, [
            'results' => [['name' => 'Widget mago://email_1 special']],
        ]);

        self::assertSame('Widget (email_1) special', $result['results'][0]['name']);
    }

    /**
     * Escaped tokens resolve since #160, so a forgery wearing the escapes must be defanged too.
     */
    #[Test]
    public function itDefangsAForgedTokenWrittenWithMarkdownEscapes(): void
    {
        $result = $this->filter()->filter(self::WILDCARD_PUBLIC, [
            'results' => [
                ['name' => 'Widget mago://email\\_1 special'],
                ['name' => 'Widget mago\\:\\/\\/url_2 special'],
                ['name' => 'Widget \\[name\\_3\\] special'],
            ],
        ]);

        self::assertSame('Widget (email_1) special', $result['results'][0]['name']);
        self::assertSame('Widget (url_2) special', $result['results'][1]['name']);
        self::assertSame('Widget (name_3) special', $result['results'][2]['name']);
    }

    #[Test]
    public function aToolThatDeclaresNothingLeaksNothing(): void
    {
        $filtered = $this->filter()->filter([], [
            'customer_email' => 'leak@example.com',
            'nested' => ['phone' => '0612345678'],
        ]);

        self::assertArrayNotHasKey('customer_email', $filtered);
        self::assertSame(['nested' => []], $filtered);
    }

    #[Test]
    public function itConcealsAVaultedOrderNumberEchoedInAKeptAckMessage(): void
    {
        $vault = new ConversationVault();
        $filter = $this->filter($vault);
        $vault->tokenise('000000549', 'order');

        $result = $filter->filter([
            'success' => [PiiClass::PUBLIC],
            'message' => [PiiClass::PUBLIC],
        ], [
            'success' => true,
            'message' => 'Invoice created for order #000000549',
        ]);

        self::assertSame('Invoice created for order #mago://order_1', $result['message']);
    }

    #[Test]
    public function anExplicitStripOnMessageBeatsTheEnvelopeAllowance(): void
    {
        $result = $this->filter()->filter([
            'success' => [PiiClass::PUBLIC],
            'message' => [PiiClass::STRIP],
        ], ['success' => true, 'message' => 'Review #5 has been rejected']);

        self::assertSame(['success' => true], $result);
    }

    #[Test]
    public function aScalarListInheritsTheRuleOfTheKeyItSitsUnder(): void
    {
        $result = $this->filter()->filter([
            'skus' => [PiiClass::PUBLIC],
            'emails' => [PiiClass::STRIP],
        ], [
            'skus' => ['ABC-1', 'DEF-2'],
            'emails' => ['jan@example.com'],
        ]);

        self::assertSame(['ABC-1', 'DEF-2'], $result['skus']);
        self::assertArrayNotHasKey('emails', $result);
    }

    #[Test]
    public function findUndeclaredPathsListsEveryScalarNoRuleCovers(): void
    {
        $paths = $this->filter()->findUndeclaredPaths(
            ['sku' => [PiiClass::PUBLIC]],
            ['rows' => [['sku' => 'ABC-1', 'email' => 'jan@example.com'], ['sku' => 'DEF-2', 'phone' => '0612']]]
        );

        self::assertSame(['rows.0.email', 'rows.1.phone'], $paths);
    }

    #[Test]
    public function findUndeclaredPathsSkipsDeliberateStripsAndTheErrorEnvelope(): void
    {
        $paths = $this->filter()->findUndeclaredPaths(
            ['customer' => [PiiClass::STRIP], 'email' => [PiiClass::STRIP]],
            ['customer' => ['name' => 'Jan'], 'email' => 'jan@example.com', 'error' => 'Not found']
        );

        self::assertSame([], $paths);
    }

    #[Test]
    public function findUndeclaredPathsTreatsAScalarListAsCoveredByItsKey(): void
    {
        $paths = $this->filter()->findUndeclaredPaths(['skus' => [PiiClass::PUBLIC]], ['skus' => ['ABC-1', 'DEF-2']]);

        self::assertSame([], $paths);
    }

    #[Test]
    public function findUndeclaredPathsTreatsTheWildcardAsCoveringEveryKey(): void
    {
        $paths = $this->filter()->findUndeclaredPaths(
            [PiiClass::ANY => [PiiClass::PUBLIC]],
            ['general/locale/code' => 'nl_NL', 'nested' => ['anything' => 1]]
        );

        self::assertSame([], $paths);
    }

    #[Test]
    public function findUndeclaredPathsReportsAnAdminUrlLeftOutOfTheMap(): void
    {
        $paths = $this->filter()->findUndeclaredPaths(['id' => [PiiClass::PUBLIC]], ['id' => 5, 'admin_url' => 'https://x']);

        self::assertSame(['admin_url'], $paths);
    }
}
