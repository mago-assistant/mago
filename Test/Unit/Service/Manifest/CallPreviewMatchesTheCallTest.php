<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Manifest;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Framework\Module\Manager as ModuleManager;
use MagoAssistant\Mago\Model\Manifest\Config\Converter;
use MagoAssistant\Mago\Service\Api\InProcess\ApiCall;
use MagoAssistant\Mago\Service\Api\InProcess\ResolvedRoute;
use MagoAssistant\Mago\Service\Api\InProcess\RouteResolver;
use MagoAssistant\Mago\Service\Manifest\ManifestTool;
use MagoAssistant\Mago\Service\Manifest\Placeholders;
use MagoAssistant\Mago\Service\Url\SecureAdminUrl;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInternalApiClient;
use MagoAssistant\Mago\Test\Unit\Fakes\ManifestToolBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The confirmation card is only a guard when it shows what is sent. For every writing action of
 * every manifest in this repository, with several inputs each, the previewed calls are held against
 * the calls the tool then makes: same method, same route, same store view, and a body in which
 * nothing is sent that the card did not show.
 */
final class CallPreviewMatchesTheCallTest extends TestCase
{
    private const ADMIN_ID = 7;
    private const MANIFESTS = [
        __DIR__ . '/../../Model/Manifest/Config/_files/mago_tools.xml',
        __DIR__ . '/../../../../docs/examples/MageOS_RMA/etc/mago_tools.xml',
        __DIR__ . '/../../../End-2-end/fixtures/MagoFixture_Manifest/etc/mago_tools.xml',
        __DIR__ . '/_files/preview_tools.xml',
    ];
    private const STEP_VALUE = '{steps.';
    private const RECORD = [
        'id' => 1,
        'entity_id' => 1,
        'increment_id' => 'R1',
        'status' => 'open',
        'status_id' => 1,
        'notify' => true,
        'email' => 'jan@example.com',
    ];

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function writes(): iterable
    {
        foreach (self::MANIFESTS as $number => $file) {
            $document = new \DOMDocument();
            $document->load($file);
            foreach ((new Converter())->convert($document) as $definition) {
                foreach ($definition['actions'] as $action) {
                    $writes = array_filter(
                        $action['steps'],
                        static fn (array $step): bool => $step['method'] !== 'GET'
                    );
                    if ($writes === []) {
                        continue;
                    }
                    foreach (self::inputs($action) as $kind => $input) {
                        // Two manifests may name their tool alike, so the file is part of the name
                        $name = '#' . $number . ' ' . $definition['name'] . '.' . $action['name'] . ' (' . $kind;
                        yield $name . ')' => [$definition, $input, self::RECORD];
                        yield $name . ', empty answers)' => [$definition, $input, []];
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $input
     * @param array<string, mixed> $answer What every read step answers with
     */
    #[Test]
    #[DataProvider('writes')]
    public function whatTheCardShowsIsWhatIsSent(array $definition, array $input, array $answer): void
    {
        $api = (new FakeInternalApiClient())->withResponseForEvery(FakeInternalApiClient::GET, $answer);
        $tool = $this->tool($definition, $api);
        self::assertNull($tool->findRefusal($input), 'the input is one the card would be shown for');

        $preview = $tool->getCallPreview($input);
        self::assertSame([], $api->calls(), 'the preview calls nothing');
        $tool->execute($input + ['_admin_user_id' => self::ADMIN_ID]);
        $sent = $api->calls();

        self::assertNotSame([], $sent, 'the action made a call');
        $position = 0;
        foreach ($sent as $call) {
            // A step that may or may not run is on the card with its condition; here it did not
            while (isset($preview[$position]['when']) && !$this->isTheSameCall($preview[$position], $call)) {
                $position++;
            }
            $where = $call['method'] . ' ' . $call['endpoint'];
            self::assertArrayHasKey($position, $preview, $where . ' is not on the card');
            $shown = $preview[$position++];

            self::assertSame($shown['method'], $call['method']);
            if (!str_contains($shown['path'], self::STEP_VALUE)) {
                self::assertSame($shown['path'], '/V1/' . $call['endpoint']);
            }
            self::assertSame($shown['store'] ?? null, $call['store_code']);
            if (in_array($call['method'], [FakeInternalApiClient::POST, FakeInternalApiClient::PUT], true)) {
                self::assertArrayHasKey('body', $shown);
                $this->assertNothingUnshown($shown, $call['payload'], $call['endpoint']);
            } else {
                self::assertArrayNotHasKey('body', $shown, 'a call without a body shows none');
                self::assertArrayNotHasKey('from_steps', $shown);
            }
        }
        foreach (array_slice($preview, $position) as $left) {
            $where = $left['method'] . ' ' . $left['path'];
            self::assertArrayHasKey('when', $left, $where . ' is on the card but never ran');
        }
    }

    /**
     * @param array<string, mixed> $shown
     * @param array<string, mixed> $call
     */
    private function isTheSameCall(array $shown, array $call): bool
    {
        return $shown['method'] === $call['method']
            && (str_contains($shown['path'], self::STEP_VALUE) || $shown['path'] === '/V1/' . $call['endpoint']);
    }

    /**
     * Every field that is sent is on the card: in the body with the same value, or named as one an
     * earlier step fills in. Every field of the body on the card is sent.
     *
     * @param array<string, mixed> $shown The previewed call
     * @param array<array-key, mixed> $sent
     */
    private function assertNothingUnshown(array $shown, array $sent, string $where): void
    {
        $body = $shown['body'];
        $fromSteps = $shown['from_steps'] ?? [];
        // The wrapper a step puts its fields in holds the fields the card lists
        if (count($body) === 1 && count($sent) === 1 && key($body) === key($sent) && is_array(reset($body))
            && is_array(reset($sent)) && !array_is_list(reset($sent))) {
            $body = reset($body);
            $sent = reset($sent);
        }
        foreach ($sent as $key => $value) {
            if (array_key_exists($key, $fromSteps)) {
                self::assertArrayNotHasKey($key, $body, $where . ': "' . $key . '" is shown twice');
                continue;
            }
            self::assertArrayHasKey($key, $body, $where . ' sends "' . $key . '", which the card does not show');
            self::assertSame($body[$key], $value, $where . ' sends another "' . $key . '" than the card shows');
        }
        foreach (array_keys($body) as $key) {
            self::assertArrayHasKey($key, $sent, $where . ': the card shows "' . $key . '", which is not sent');
        }
    }

    /**
     * What the model may send for an action: only what it has to, everything, and everything with
     * values that are awkward in a route or a body.
     *
     * @param array<string, mixed> $action
     * @return array<string, array<string, mixed>>
     */
    private static function inputs(array $action): array
    {
        $required = ['action' => $action['name']];
        $all = $required;
        $awkward = $required;
        foreach ($action['params'] as $name => $param) {
            $inPath = $param['in'] === 'path' || self::isInAPath($action, (string)$name);
            $plain = self::value($param, false);
            $all[$name] = $plain;
            // A slash in a route segment is refused before the card; a space and an ampersand are not
            $awkward[$name] = $inPath && $param['type'] === 'string' ? 'a b&c' : self::value($param, true);
            if ($param['required'] || $inPath) {
                $required[$name] = $plain;
            }
        }

        return ['required only' => $required, 'everything' => $all, 'awkward values' => $awkward];
    }

    /**
     * @param array<string, mixed> $action
     */
    private static function isInAPath(array $action, string $name): bool
    {
        foreach ($action['steps'] as $step) {
            if (in_array($name, (new Placeholders())->names($step['path']), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $param
     */
    private static function value(array $param, bool $awkward): mixed
    {
        if ($param['enum'] !== []) {
            $word = $awkward ? end($param['enum']) : reset($param['enum']);

            return $param['type'] === 'array' ? [$word] : $word;
        }

        return match ($param['type']) {
            'integer' => $awkward ? 0 : 7,
            'number' => $awkward ? 0.5 : 2.5,
            'boolean' => !$awkward,
            'array' => ($param['items'] ?? 'string') === 'integer' ? [3, 4] : ($awkward ? ['a b', 'ç/é'] : ['one']),
            default => $awkward ? 'a b/ç & {entity_id} <b> "q"' : 'text',
        };
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function tool(array $definition, FakeInternalApiClient $api): ManifestTool
    {
        $moduleManager = $this->createStub(ModuleManager::class);
        $moduleManager->method('isEnabled')->willReturn(true);

        return ManifestToolBuilder::build(
            $definition,
            $api,
            new SecureAdminUrl($this->createStub(BackendUrl::class)),
            $moduleManager,
            new class extends RouteResolver {
                public function __construct()
                {
                }

                public function resolve(ApiCall $call): ResolvedRoute
                {
                    return new ResolvedRoute(
                        'Service',
                        'method',
                        $call->httpMethod . ' generic/' . substr_count($call->endpoint, '/'),
                        [],
                        []
                    );
                }
            }
        );
    }
}
