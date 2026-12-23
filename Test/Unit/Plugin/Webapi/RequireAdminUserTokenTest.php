<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Plugin\Webapi;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\AreaList;
use Magento\Framework\Config\ScopeInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Stdlib\Cookie\CookieReaderInterface;
use Magento\Framework\Stdlib\StringUtils;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Request\DeserializerFactory;
use Magento\Webapi\Controller\Rest\RequestValidator;
use Magento\Webapi\Controller\Rest\Router;
use Magento\Webapi\Controller\Rest\Router\Route;
use MagoAssistant\Mago\Api\WebApi\IndexerManagementInterface;
use MagoAssistant\Mago\Plugin\Webapi\RequireAdminUserToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RequireAdminUserTokenTest extends TestCase
{
    private const PRODUCT_REPOSITORY = 'Magento\Catalog\Api\ProductRepositoryInterface';

    /**
     * The async bulk route PUT /async/bulk/V1/products/bySku also matches the regular route
     * PUT /V1/products/:sku. When that match left sku=bySku on the shared request, the bulk resolver
     * merged it into the list of entities and refused the request (#390).
     */
    #[Test]
    public function itDoesNotAddTheMatchedRouteParametersToTheRequest(): void
    {
        $request = $this->request('/rest/all/async/bulk/V1/products/bySku');
        $plugin = $this->plugin($request, self::PRODUCT_REPOSITORY, ['sku' => 'bySku'], $this->adminUser());

        $plugin->afterValidate($this->createStub(RequestValidator::class), null);

        $this->assertSame([], $request->getParams());
    }

    #[Test]
    public function itRefusesAMagoRouteWithoutAnAdminUserToken(): void
    {
        $request = $this->request('/rest/all/V1/mago/indexers/reindex');
        $integration = $this->userContext(UserContextInterface::USER_TYPE_INTEGRATION, 7);
        $plugin = $this->plugin($request, IndexerManagementInterface::class, [], $integration);

        $this->expectException(AuthorizationException::class);

        $plugin->afterValidate($this->createStub(RequestValidator::class), null);
    }

    #[Test]
    public function itLetsAMagoRouteThroughWithAnAdminUserToken(): void
    {
        $request = $this->request('/rest/all/V1/mago/indexers/reindex');
        $plugin = $this->plugin($request, IndexerManagementInterface::class, [], $this->adminUser());

        $this->assertTrue($plugin->afterValidate($this->createStub(RequestValidator::class), true));
    }

    /**
     * @param array<string, string> $routeParams what the router sets on the request it matches,
     *     the way Magento's Router::match() does
     */
    private function plugin(
        Request $request,
        string $serviceClass,
        array $routeParams,
        UserContextInterface $userContext
    ): RequireAdminUserToken {
        $route = $this->createStub(Route::class);
        $route->method('getServiceClass')->willReturn($serviceClass);

        $router = $this->createStub(Router::class);
        $router->method('match')->willReturnCallback(
            static function (Request $matched) use ($route, $routeParams): Route {
                $matched->setParams($routeParams);
                return $route;
            }
        );

        return new RequireAdminUserToken($router, $request, $userContext, [IndexerManagementInterface::class]);
    }

    private function request(string $path): Request
    {
        $areaList = $this->createStub(AreaList::class);
        $areaList->method('getFrontName')->willReturn('rest');
        $scope = $this->createStub(ScopeInterface::class);
        $scope->method('getCurrentScope')->willReturn('webapi_rest');

        return new Request(
            $this->createStub(CookieReaderInterface::class),
            new StringUtils(),
            $areaList,
            $scope,
            $this->createStub(DeserializerFactory::class),
            'http://localhost' . $path
        );
    }

    private function adminUser(): UserContextInterface
    {
        return $this->userContext(UserContextInterface::USER_TYPE_ADMIN, 1);
    }

    private function userContext(int $userType, int $userId): UserContextInterface
    {
        $userContext = $this->createStub(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($userType);
        $userContext->method('getUserId')->willReturn($userId);

        return $userContext;
    }
}
