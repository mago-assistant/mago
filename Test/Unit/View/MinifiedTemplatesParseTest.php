<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\View;

use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\View\Template\Html\Minifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * With Minify Html on (Stores > Configuration > Advanced > Developer, default and production mode),
 * Magento renders a minified copy of each template. A template can parse on its own and still break
 * there: in #374 a nowdoc in the chat panel became a parse error, which takes down every admin page.
 * Every template under view/ runs through Magento's minifier here and has to parse afterwards.
 */
final class MinifiedTemplatesParseTest extends TestCase
{
    private const VIEW_DIR = __DIR__ . '/../../../view';

    /**
     * @return array<string, array{0: string}>
     */
    public static function templates(): array
    {
        $viewDir = (string)realpath(self::VIEW_DIR);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($viewDir, \FilesystemIterator::SKIP_DOTS)
        );

        $cases = [];
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'phtml') {
                $cases[substr($file->getPathname(), strlen($viewDir) + 1)] = [$file->getPathname()];
            }
        }
        ksort($cases);

        return $cases;
    }

    #[Test]
    #[DataProvider('templates')]
    public function itStillParsesOnceMagentoMinifiedIt(string $template): void
    {
        $minified = $this->minify($template);

        try {
            token_get_all($minified, TOKEN_PARSE);
        } catch (\ParseError $e) {
            self::fail(sprintf(
                "%s does not parse once minified: %s\nThe minifier puts the PHP on one line and only"
                . ' sets aside heredocs closed by "NAME;". Use <<<NAME … NAME; instead of a nowdoc.',
                basename($template),
                $e->getMessage()
            ));
        }

        $this->addToAssertionCount(1);
    }

    private function minify(string $template): string
    {
        $minified = null;
        $output = $this->createStub(WriteInterface::class);
        $output->method('isExist')->willReturn(true);
        $output->method('writeFile')->willReturnCallback(
            static function (string $path, string $content) use (&$minified): int {
                $minified = $content;
                return strlen($content);
            }
        );

        $root = $this->createStub(ReadInterface::class);
        $root->method('getRelativePath')->willReturnArgument(0);

        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($output);
        $filesystem->method('getDirectoryRead')->willReturn($root);

        $source = $this->createStub(ReadInterface::class);
        $source->method('readFile')->willReturn((string)file_get_contents($template));
        $readFactory = $this->createStub(ReadFactory::class);
        $readFactory->method('create')->willReturn($source);

        (new Minifier($filesystem, $readFactory))->minify($template);

        self::assertIsString($minified, 'The minifier wrote no output for ' . basename($template));

        return $minified;
    }
}
