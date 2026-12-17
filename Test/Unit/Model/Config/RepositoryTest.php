<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\Config;

use Magento\Config\Model\ResourceModel\Config as ConfigData;
use Magento\Config\Model\ResourceModel\Config\Data\CollectionFactory as ConfigDataCollectionFactory;
use Magento\Framework\App\Config\ScopeCodeResolver;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\ScopeInterface;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;
use MagoAssistant\Mago\Model\Config\Repository;
use MagoAssistant\Mago\Model\Config\SystemPromptBuilder;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLocaleResolver;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeEncryptor;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeInstalledPackages;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeModuleInfoRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeProductMetadata;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeScopeConfig;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeStoreManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RepositoryTest extends TestCase
{
    private ?FakeModuleInfoRepository $moduleInfo = null;
    private ?FakeInstalledPackages $installedPackages = null;

    #[Test]
    #[DataProvider('extensionVersions')]
    public function itReportsTheInstalledVersion(string $version, string $reference, string $expected): void
    {
        $this->moduleInfo = (new FakeModuleInfoRepository())
            ->withModule(RepositoryInterface::EXTENSION_CODE, 'mago-assistant/magento2-mago', $version);
        $this->installedPackages = (new FakeInstalledPackages())
            ->withPackage('mago-assistant/magento2-mago', $version, reference: $reference);

        self::assertSame($expected, $this->repository([])->getExtensionVersion());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function extensionVersions(): array
    {
        return [
            'tag' => ['v1.2.0', '7fa5a644c9af', 'v1.2.0'],
            'tag without v' => ['1.2.0', '7fa5a644c9af', 'v1.2.0'],
            'branch' => ['dev-main', '7fa5a644c9af', 'dev-main (7fa5a64)'],
            'branch without a known commit' => ['dev-main', '', 'dev-main'],
            'unknown' => ['', '', 'unknown'],
        ];
    }

    #[Test]
    public function aStoreViewSettingCannotSwitchTheAssistantBackOn(): void
    {
        $repository = $this->repositoryWith((new FakeScopeConfig([Repository::XML_PATH_EXTENSION_ENABLE => '0']))
            ->withScopeValue(ScopeInterface::SCOPE_STORE, Repository::XML_PATH_EXTENSION_ENABLE, '1')
            ->withScopeValue(ScopeInterface::SCOPE_WEBSITE, Repository::XML_PATH_EXTENSION_ENABLE, '1'));

        self::assertFalse($repository->isEnabled());
        self::assertFalse($repository->isEnabled(1));
    }

    #[Test]
    public function aStoreViewSettingCannotSwitchTheAssistantOff(): void
    {
        $repository = $this->repositoryWith((new FakeScopeConfig([Repository::XML_PATH_EXTENSION_ENABLE => '1']))
            ->withScopeValue(ScopeInterface::SCOPE_STORE, Repository::XML_PATH_EXTENSION_ENABLE, '0'));

        self::assertTrue($repository->isEnabled());
    }

    #[Test]
    public function itReturnsAConfiguredHexAccentColor(): void
    {
        $repository = $this->repository([RepositoryInterface::XML_PATH_ACCENT_COLOR => '#1a2B3c']);

        self::assertSame('#1a2B3c', $repository->getAccentColor());
    }

    #[Test]
    #[DataProvider('invalidColors')]
    public function itFallsBackToTheDefaultAccentColorWhenTheConfiguredValueIsNotAHexColor(string $value): void
    {
        $repository = $this->repository([RepositoryInterface::XML_PATH_ACCENT_COLOR => $value]);

        self::assertSame('#F26322', $repository->getAccentColor());
    }

    #[Test]
    public function itFallsBackToTheDefaultAccentColorWhenNothingIsConfigured(): void
    {
        self::assertSame('#F26322', $this->repository([])->getAccentColor());
    }

    #[Test]
    public function itReturnsAConfiguredHexTextColor(): void
    {
        $repository = $this->repository([RepositoryInterface::XML_PATH_TEXT_COLOR => '#000000']);

        self::assertSame('#000000', $repository->getTextColor());
    }

    #[Test]
    #[DataProvider('invalidColors')]
    public function itFallsBackToTheDefaultTextColorWhenTheConfiguredValueIsNotAHexColor(string $value): void
    {
        $repository = $this->repository([RepositoryInterface::XML_PATH_TEXT_COLOR => $value]);

        self::assertSame('#FFFFFF', $repository->getTextColor());
    }

    #[Test]
    public function itKeepsVoiceInputOffWhenNothingIsConfigured(): void
    {
        self::assertFalse($this->repository([])->isVoiceInputEnabled());
    }

    #[Test]
    public function itTurnsVoiceInputOnWhenEnabled(): void
    {
        $repository = $this->repository([RepositoryInterface::XML_PATH_VOICE_INPUT => '1']);

        self::assertTrue($repository->isVoiceInputEnabled());
    }

    #[Test]
    public function itKeepsVoiceInputOffWhenDisabled(): void
    {
        $repository = $this->repository([RepositoryInterface::XML_PATH_VOICE_INPUT => '0']);

        self::assertFalse($repository->isVoiceInputEnabled());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function displayModes(): array
    {
        return [
            'button only' => ['button', RepositoryInterface::DISPLAY_MODE_BUTTON],
            'chat bar only' => ['chat_bar', RepositoryInterface::DISPLAY_MODE_CHAT_BAR],
            'both' => ['both', RepositoryInterface::DISPLAY_MODE_BOTH],
            // An unknown or missing value must never leave admins without a way into the chat
            'unknown' => ['sidebar', RepositoryInterface::DISPLAY_MODE_BOTH],
            'not configured' => ['', RepositoryInterface::DISPLAY_MODE_BOTH],
        ];
    }

    #[Test]
    #[DataProvider('displayModes')]
    public function itReadsTheDisplayModeAndFallsBackToBoth(string $stored, string $expected): void
    {
        $config = $stored === '' ? [] : [RepositoryInterface::XML_PATH_DISPLAY_MODE => $stored];

        self::assertSame($expected, $this->repository($config)->getDisplayMode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidColors(): array
    {
        return [
            'css injection' => ['#fff;}</style><script>alert(1)</script>'],
            'trailing declaration' => ['#F26322; background: url(https://evil.example)'],
            'named color' => ['red'],
            'short hex' => ['#fff'],
            'missing hash' => ['F26322'],
            'non hex digits' => ['#GGGGGG'],
            'trailing newline' => ["#F26322\n"],
        ];
    }

    /**
     * @param array<string, string> $config
     */
    private function repository(array $config): Repository
    {
        return $this->repositoryWith(new FakeScopeConfig($config));
    }

    private function repositoryWith(FakeScopeConfig $scopeConfig): Repository
    {
        return new Repository(
            new FakeStoreManager(),
            $scopeConfig,
            $this->withoutConstructor(ConfigDataCollectionFactory::class),
            $this->withoutConstructor(ConfigData::class),
            new Json(),
            new FakeProductMetadata(),
            new FakeEncryptor(),
            $this->withoutConstructor(ResourceConnection::class),
            $this->withoutConstructor(ScopeCodeResolver::class),
            $this->withoutConstructor(DateTime::class),
            $this->withoutConstructor(SystemPromptBuilder::class),
            new FakeLocaleResolver(),
            $this->moduleInfo ?? new FakeModuleInfoRepository(),
            $this->installedPackages ?? new FakeInstalledPackages()
        );
    }

    /**
     * The color getters only read scope config; the other dependencies are never touched.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function withoutConstructor(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
