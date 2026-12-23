<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Plugin\Webapi;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Webapi\Controller\Rest\RequestValidator;
use Magento\Webapi\Controller\Rest\Router;

class RequireAdminUserToken
{
    /**
     * @param Router $router
     * @param Request $request
     * @param UserContextInterface $userContext
     * @param string[] $serviceClasses
     */
    public function __construct(
        private readonly Router $router,
        private readonly Request $request,
        private readonly UserContextInterface $userContext,
        private readonly array $serviceClasses = []
    ) {
    }

    /**
     * @param RequestValidator $subject
     * @param mixed $result
     * @return mixed
     * @throws AuthorizationException
     */
    public function afterValidate(RequestValidator $subject, mixed $result): mixed
    {
        // The router stores the matched route's parameters on the request it is given. This plugin
        // also runs for the async bulk validator, which matches with its own router, so matching the
        // shared request here would add parameters of a different route to the bulk request.
        $route = $this->router->match(clone $this->request);
        if (!in_array($route->getServiceClass(), $this->serviceClasses, true)) {
            return $result;
        }

        $isAdmin = (int)$this->userContext->getUserType() === UserContextInterface::USER_TYPE_ADMIN;
        if (!$isAdmin || !(int)$this->userContext->getUserId()) {
            throw new AuthorizationException(__('This endpoint requires an admin user token.'));
        }

        return $result;
    }
}
