<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Manifest;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Webapi\Exception as WebapiException;
use MagoAssistant\Mago\Service\Api\InProcess\ApiCall;
use MagoAssistant\Mago\Service\Api\InProcess\ResolvedRoute;
use MagoAssistant\Mago\Service\Api\InProcess\RouteResolver;
use MagoAssistant\Mago\Service\Error\ErrorReporter;

/**
 * Keeps a call on the route its manifest step names.
 *
 * Magento matches a literal route before one with a variable: with path="faq/{code}" the value
 * "search" would run /V1/faq/search instead of /V1/faq/:code, and its answer would be read with
 * this action's field rules. The route a call reaches may therefore not depend on a value the
 * model or an earlier step supplied: with a neutral value in that place it has to be the same
 * route. A parameter with an enum is exempt, since its values are the manifest's own
 * (rma/{id}/{transition} with transition one of approve, reject).
 *
 * A value that would lead the call to one of Mago's own routes is refused outright; a manifest that
 * names one is not loaded at all (LoadGuard).
 *
 * A route that does not exist is left to the call, which answers with that. A lookup that fails
 * for any other reason is not: the route is then unknown, so the call is refused and the failure
 * logged, instead of the check quietly passing.
 *
 * @phpstan-import-type ActionDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 * @phpstan-import-type StepDef from \MagoAssistant\Mago\Model\Manifest\Config\Converter
 */
class RouteGuard
{
    private const ROUTE_PROBE = '0';
    private const OTHER_ROUTE = 'A value is the name of another route, so nothing was called. Use the id or code '
        . 'of a record for ';
    private const OWN_ROUTE = 'A tool does not call the routes of Mago itself, so nothing was called for ';
    private const UNCHECKED = 'The route could not be checked, so nothing was called for ';
    private const SEARCH_CRITERIA = SearchCriteriaInterface::class;
    private const LOG_CONTEXT = 'Manifest Route Guard';

    /**
     * Routes looked up during this request, by method and path: the route, null when there is
     * none, false when the lookup itself failed.
     *
     * @var array<string, ResolvedRoute|false|null>
     */
    private array $routes = [];

    public function __construct(
        private readonly RouteResolver $routeResolver,
        private readonly Placeholders $placeholders,
        private readonly ParamResolver $params,
        private readonly ErrorReporter $errorReporter,
        private readonly LoadGuard $loadGuard
    ) {
    }

    /**
     * Checked before the first step, and before the confirmation card: the steps whose path is
     * made of parameters only. A path built from an earlier step's answer is checked at its call.
     *
     * @param ActionDef $action
     * @param array<string, mixed> $values
     */
    public function refusal(array $action, array $values): ?string
    {
        foreach ($action['steps'] as $step) {
            $names = $this->placeholders->names($step['path']);
            if ($names === [] || array_diff($names, array_keys($values)) !== []) {
                continue;
            }
            foreach ($names as $name) {
                if ($this->params->holdsToken($values[$name])) {
                    continue 2;
                }
            }
            $path = $this->placeholders->render($step['path'], $values, [], true);
            $refusal = $this->refusalAt($action, $step, $path, $values, []);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * Why the step may not be called with this path, or null when it stays on its route.
     *
     * @param ActionDef $action
     * @param StepDef $step
     * @param array<string, mixed> $values
     * @param array<string, array<array-key, mixed>> $steps
     */
    public function refusalAt(array $action, array $step, string $path, array $values, array $steps): ?string
    {
        if ($this->loadGuard->isOwnRoute($path)) {
            return self::OWN_ROUTE . $action['name'] . '.';
        }
        $free = array_filter(
            $this->placeholders->names($step['path']),
            static fn (string $name): bool => ($action['params'][$name]['enum'] ?? []) === []
        );
        if ($free === []) {
            return null;
        }
        $actual = $this->routeOf($step['method'], $path);
        if ($actual === null) {
            // No such route: the call itself answers with that
            return null;
        }
        if ($actual === false) {
            return self::UNCHECKED . $action['name'] . '.';
        }
        foreach ($free as $name) {
            $template = str_replace('{' . $name . '}', self::ROUTE_PROBE, $step['path']);
            $probe = $this->routeOf($step['method'], $this->placeholders->render($template, $values, $steps, true));
            if ($probe === false) {
                return self::UNCHECKED . $action['name'] . '.';
            }
            if ($probe !== $actual) {
                return self::OTHER_ROUTE . $action['name'] . '.';
            }
        }

        return null;
    }

    /**
     * Whether the route is a search (its service takes search criteria). Called without criteria
     * such a route answers with every row there is, so it always gets a page size, also when the
     * manifest declares no filter, page size or sort for it.
     */
    public function takesSearchCriteria(string $method, string $path): bool
    {
        $route = $this->route($method, $path);
        if (!$route instanceof ResolvedRoute) {
            return false;
        }
        try {
            if (!method_exists($route->serviceClass, $route->serviceMethod)) {
                return false;
            }
            $service = new \ReflectionMethod($route->serviceClass, $route->serviceMethod);
            foreach ($service->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof \ReflectionNamedType && is_a($type->getName(), self::SEARCH_CRITERIA, true)) {
                    return true;
                }
                // Typed in the docblock only, as many service contracts are
                $documented = '/@param\s+\S*SearchCriteriaInterface\s+\$' . $parameter->getName() . '\b/';
                if ($type === null && preg_match($documented, (string)$service->getDocComment()) === 1) {
                    return true;
                }
            }
        } catch (\Throwable $exception) {
            $this->report($exception);
        }

        return false;
    }

    /**
     * The route as one comparable text, null when there is none, false when it could not be told.
     */
    private function routeOf(string $method, string $path): string|false|null
    {
        $route = $this->route($method, $path);

        return $route instanceof ResolvedRoute
            ? $route->serviceClass . '::' . $route->serviceMethod . ' ' . $route->routePath
            : $route;
    }

    private function route(string $method, string $path): ResolvedRoute|false|null
    {
        $key = $method . ' ' . $path;
        if (!array_key_exists($key, $this->routes)) {
            try {
                $this->routes[$key] = $this->routeResolver->resolve(new ApiCall($method, $path, [], [], 0, null));
            } catch (WebapiException $exception) {
                if ($exception->getHttpCode() === WebapiException::HTTP_NOT_FOUND) {
                    $this->routes[$key] = null;
                } else {
                    $this->routes[$key] = false;
                    $this->report($exception);
                }
            } catch (\Throwable $exception) {
                $this->routes[$key] = false;
                $this->report($exception);
            }
        }

        return $this->routes[$key];
    }

    private function report(\Throwable $exception): void
    {
        try {
            $this->errorReporter->log(self::LOG_CONTEXT, $exception);
        } catch (\Throwable) {
            return;
        }
    }
}
