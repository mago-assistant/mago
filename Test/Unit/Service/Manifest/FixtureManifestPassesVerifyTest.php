<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Manifest;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Webapi\Exception as WebapiException;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Manifest\Config\Converter;
use MagoAssistant\Mago\Service\Acl\ToolAccess;
use MagoAssistant\Mago\Service\Api\InProcess\ApiCall;
use MagoAssistant\Mago\Service\Api\InProcess\ResolvedRoute;
use MagoAssistant\Mago\Service\Api\InProcess\RouteResolver;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Manifest\LoadGuard;
use MagoAssistant\Mago\Service\Manifest\ManifestChecker;
use MagoAssistant\Mago\Service\Manifest\ManifestTool;
use MagoAssistant\Mago\Service\Manifest\Placeholders;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Skills\SwitchOnCheck;
use MagoAssistant\Mago\Service\Tool\Verify\AclResourceIndex;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Service\Tool\Verify\ToolVerifier;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAclResourceProvider;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeAuthorization;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakePermissionChecker;
use MagoAssistant\Mago\Test\Unit\Fakes\ManifestToolBuilder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A manifest tool is switched on only when verify finds no fault in it, so the manifest the
 * End-2-end suite switches on must be one verify passes: the whole of mago:tool:verify, run here
 * against Magento's own CMS block routes and resource as webapi.xml and acl.xml declare them.
 */
final class FixtureManifestPassesVerifyTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../End-2-end/fixtures/MagoFixture_Manifest/etc/mago_tools.xml';

    #[Test]
    public function theEndToEndFixtureHasNoFailures(): void
    {
        $routes = $this->routes();
        $acl = new AclResourceIndex(FakeAclResourceProvider::withResources('Magento_Cms::block'));
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('isEnabled')->willReturn(true);
        $verifier = new ToolVerifier(
            new PrivacyFilter(new ConversationVault(), new PiiHeuristic()),
            $acl,
            new ToolAccess(new FakeAuthorization(), new FakePermissionChecker()),
            new ManifestChecker($routes, $acl, $moduleManager, new Placeholders())
        );

        $found = (new SwitchOnCheck(
            $verifier,
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic())
        ))->of($this->tool($routes, $moduleManager));

        self::assertSame([], $found['failures']);
    }

    /**
     * Before verify there is the load: a manifest that declares what no manifest may is not read
     * at all. The fixture and the reference manifest in the docs both have to get past it, which
     * includes being named after their module.
     */
    #[Test]
    public function theShippedManifestsAreLoaded(): void
    {
        $guard = new LoadGuard(new Placeholders());
        $manifests = [
            self::FIXTURE => 'magofixture_manifest',
            __DIR__ . '/../../../../docs/examples/MageOS_RMA/etc/mago_tools.xml' => 'mageos_rma',
        ];
        foreach ($manifests as $file => $name) {
            $document = new \DOMDocument();
            $document->load($file);
            $tools = (new Converter())->convert($document);

            self::assertSame([$name], array_keys($tools), $file);
            self::assertNull($guard->refusal($tools[$name]), $file);
        }
    }

    private function tool(RouteResolver $routes, ModuleManager $moduleManager): ManifestTool
    {
        $document = new \DOMDocument();
        $document->load(self::FIXTURE);
        $definitions = (new Converter())->convert($document);

        return ManifestToolBuilder::build(
            reset($definitions),
            new FakeInternalApiClient(),
            new SecureAdminUrl($this->createStub(BackendUrl::class)),
            $moduleManager,
            $routes
        );
    }

    private function routes(): RouteResolver
    {
        return new class extends RouteResolver {
            private const ROUTES = [
                'GET cmsBlock/search' => ['/V1/cmsBlock/search', 'getList'],
                'POST cmsBlock' => ['/V1/cmsBlock', 'save'],
            ];

            public function __construct()
            {
            }

            public function resolve(ApiCall $call): ResolvedRoute
            {
                $route = self::ROUTES[$call->httpMethod . ' ' . $call->endpoint] ?? null;
                if ($route === null) {
                    throw new WebapiException(
                        __('Request does not match any route.'),
                        0,
                        WebapiException::HTTP_NOT_FOUND
                    );
                }

                return new ResolvedRoute(
                    \Magento\Cms\Api\BlockRepositoryInterface::class,
                    $route[1],
                    $route[0],
                    ['Magento_Cms::block'],
                    []
                );
            }
        };
    }
}
