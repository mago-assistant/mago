<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Fakes;

use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\InternalApiClientInterface;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Api\InProcess\RouteResolver;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Manifest\CallPreview;
use MagoAssistant\Mago\Service\Manifest\LoadGuard;
use MagoAssistant\Mago\Service\Manifest\ManifestTool;
use MagoAssistant\Mago\Service\Manifest\ParamResolver;
use MagoAssistant\Mago\Service\Manifest\Placeholders;
use MagoAssistant\Mago\Service\Manifest\RouteGuard;
use MagoAssistant\Mago\Service\Manifest\StepRequest;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use Psr\Log\LoggerInterface;

/**
 * A manifest tool wired as the object manager wires it, with the real collaborators: only what
 * reaches outside (the API client, the route table, the admin url, the module list) is the test's.
 */
final class ManifestToolBuilder
{
    /**
     * @param array<string, mixed> $definition
     */
    public static function build(
        array $definition,
        InternalApiClientInterface $apiClient,
        SecureAdminUrl $adminUrl,
        ModuleManager $moduleManager,
        RouteResolver $routes,
        ?LoggerInterface $errorLog = null
    ): ManifestTool {
        $placeholders = new Placeholders();
        $params = new ParamResolver($placeholders);
        $request = new StepRequest($placeholders, $params);
        $errorReporter = new ErrorReporter(
            new ErrorLogger($errorLog ?? new FakeLogger(), new Json()),
            new PiiHeuristic()
        );

        return new ManifestTool(
            $definition,
            $apiClient,
            $placeholders,
            $adminUrl,
            $moduleManager,
            $params,
            new RouteGuard($routes, $placeholders, $params, $errorReporter, new LoadGuard($placeholders)),
            $request,
            new CallPreview($placeholders, $params, $request)
        );
    }
}
