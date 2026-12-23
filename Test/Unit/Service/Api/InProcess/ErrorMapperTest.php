<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Api\InProcess;

use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Framework\Phrase\RendererInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Webapi\Exception as WebapiException;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Api\InProcess\AccessDeniedException;
use MagoAssistant\Mago\Service\Api\InProcess\ErrorMapper;
use MagoAssistant\Mago\Service\Api\InProcess\Guard\DesignChangeRefusedException;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeExceptionMasker;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ErrorMapperTest extends TestCase
{
    private FakeLogger $logger;
    private ErrorMapper $errorMapper;
    private ?RendererInterface $previousRenderer = null;

    protected function setUp(): void
    {
        $this->logger = new FakeLogger();
        $this->errorMapper = new ErrorMapper(
            new FakeExceptionMasker(),
            new ErrorReporter(new ErrorLogger($this->logger, new Json()), new PiiHeuristic())
        );
        $this->previousRenderer = Phrase::getRenderer();
    }

    protected function tearDown(): void
    {
        if ($this->previousRenderer !== null) {
            Phrase::setRenderer($this->previousRenderer);
        }
    }

    #[Test]
    public function itReportsAMissingEntityAsResourceNotFound(): void
    {
        $error = $this->errorMapper->toError(new NoSuchEntityException(__('The product with SKU "%1" does not exist.', 'x')));

        self::assertSame(['error' => 'Resource not found', 'error_code' => 'not_found'], $error);
    }

    #[Test]
    public function itKeepsMagentosDesignRefusalAndNamesThePermissionInsteadOfMaskingIt(): void
    {
        $refusal = new AuthorizationException(__('You are not allowed to change CMS pages design settings'));

        $error = $this->errorMapper->toError(
            DesignChangeRefusedException::fromCoreRefusal($refusal, 'Magento_Cms::save_design')
        );

        self::assertSame(
            [
                'error' => 'You are not allowed to change CMS pages design settings. '
                    . 'This needs the Magento_Cms::save_design permission.',
                'error_code' => 'access_denied',
            ],
            $error
        );
    }

    #[Test]
    public function itNamesTheMissingAclResourceWhenTheRouteIsDenied(): void
    {
        $error = $this->errorMapper->toError(
            new AccessDeniedException(__('The admin user is not allowed to use %1.', 'Magento_Sales::actions_cancel'))
        );

        self::assertSame(
            [
                'error' => 'You do not have permission to access this data. '
                    . 'The admin user is not allowed to use Magento_Sales::actions_cancel.',
                'error_code' => 'access_denied',
            ],
            $error
        );
    }

    #[Test]
    public function itReportsAnAuthorizationFailureInsideTheServiceAsMissingPermission(): void
    {
        $error = $this->errorMapper->toError(new AuthorizationException(__('Not allowed to edit the product\'s design attributes')));

        self::assertSame(
            ['error' => 'You do not have permission to access this data', 'error_code' => 'access_denied'],
            $error
        );
    }

    #[Test]
    public function itReportsAForbiddenResponseAsMissingPermission(): void
    {
        $error = $this->errorMapper->toError(
            new WebapiException(__('Forbidden'), 0, WebapiException::HTTP_FORBIDDEN)
        );

        self::assertSame(
            ['error' => 'You do not have permission to access this data', 'error_code' => 'access_denied'],
            $error
        );
    }

    #[Test]
    public function itKeepsTheRouteMessageInTheMaskedLogUnderTheReferenceTheToolReceives(): void
    {
        $error = $this->errorMapper->toError(new LocalizedException(
            __('Cannot update "%1" for %2', 'Sample Person', 'person@example.test')
        ));

        self::assertSame(['error'], array_keys($error));
        self::assertMatchesRegularExpression(
            '/^The store could not complete the request\. Reference: [0-9a-f]{8}$/',
            $error['error']
        );
        $log = implode("\n", $this->logger->getMessages());
        self::assertStringContainsString('[' . substr($error['error'], -8) . ']', $log);
        self::assertStringContainsString('Cannot update', $log);
        self::assertStringNotContainsString('person@example.test', $log);
    }

    #[Test]
    public function aWebApiMessageIsUntrustedEvenWithoutPlaceholders(): void
    {
        $error = $this->errorMapper->toError(new WebapiException(__('Sample Person submitted private text')));

        self::assertStringNotContainsString('Sample Person', $error['error']);
        self::assertStringContainsString('Reference: ', $error['error']);
    }

    /**
     * AddConfigurableVariantsAction recognises "The product is already attached." by its English
     * text, so a translated interface locale must not reach the message.
     */
    #[Test]
    public function itKeepsTheMessageUntranslated(): void
    {
        Phrase::setRenderer(new class implements RendererInterface {
            public function render(array $source, array $arguments): string
            {
                return 'Het product is al gekoppeld.';
            }
        });

        $error = $this->errorMapper->toError(new LocalizedException(__('The product is already attached.')));

        self::assertSame(['error' => 'The product is already attached.'], $error);
    }

    #[Test]
    public function itDoesNotAllowArbitraryTextAroundAKnownMessage(): void
    {
        $error = $this->errorMapper->toError(new LocalizedException(__('The product is already attached. %1', 'Private')));

        self::assertStringNotContainsString('Private', $error['error']);
        self::assertStringContainsString('Reference: ', $error['error']);
    }

    #[Test]
    public function itKeepsTheWholeTypeErrorLocal(): void
    {
        $error = $this->errorMapper->toError(new \TypeError(
            'Magento\Sales\Model\OrderRepository::get(): Argument #1 ($id) must be of type int, string given, '
            . 'called in /var/www/html/vendor/magento/framework/Webapi/ServiceInputProcessor.php on line 210'
        ));

        self::assertStringNotContainsString('Argument', $error['error']);
        self::assertStringNotContainsString('/var', $error['error']);
        self::assertStringContainsString('Reference: ', $error['error']);
    }

    #[Test]
    public function itMasksAnErrorThatCrashedTheServiceAsAnInternalError(): void
    {
        $error = $this->errorMapper->toError(new \Error('Call to a member function getId() on null'));

        self::assertStringContainsString('Reference: ', $error['error']);
        self::assertStringNotContainsString('getId()', $error['error']);
        self::assertStringContainsString('getId()', implode("\n", $this->logger->getMessages()));
    }
}
