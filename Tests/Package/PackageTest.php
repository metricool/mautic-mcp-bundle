<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Package;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * The package itself: PHP syntax, composer.json and the same version everywhere.
 */
final class PackageTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    /** Every PHP file has valid syntax. */
    public function testPhpSyntax(): void
    {
        $errors = [];
        foreach ($this->phpFiles() as $file) {
            $lint = new Process([PHP_BINARY, '-l', $file->getPathname()]);
            if (0 !== $lint->run()) {
                $errors[] = $lint->getOutput().$lint->getErrorOutput();
            }
        }

        self::assertSame([], $errors);
    }

    /** VERSION has the form x.y.z. */
    public function testVersionFormat(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $this->version());
    }

    /** composer.json has no version, because Packagist takes it from the git tags. */
    public function testComposerJsonHasNoVersion(): void
    {
        $package = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('version', $package);
    }

    /** The changelog has an entry for the version. */
    public function testChangelogHasTheVersion(): void
    {
        self::assertMatchesRegularExpression(
            '/^## \[?'.preg_quote($this->version(), '/').'[\] ]/m',
            (string) file_get_contents(self::ROOT.'/CHANGELOG.md')
        );
    }

    /** The plugin configuration has the version. */
    public function testPluginConfigHasTheVersion(): void
    {
        self::assertSame($this->version(), (require self::ROOT.'/Config/config.php')['version'] ?? null);
    }

    /** Every VERSION constant has the version. */
    public function testVersionConstants(): void
    {
        $versions = [];
        foreach ($this->phpFiles()->exclude('Tests') as $file) {
            preg_match_all("/const VERSION = '([^']*)'/", $file->getContents(), $matches);
            $versions = array_merge($versions, $matches[1]);
        }

        self::assertSame([$this->version()], array_values(array_unique($versions)));
    }

    /** Composer accepts composer.json. */
    public function testComposerValidate(): void
    {
        $validate = new Process(
            ['composer', 'validate', '--strict', '--no-check-lock', '--no-check-publish'],
            self::ROOT,
            ['COMPOSER_ROOT_VERSION' => $this->version()]
        );

        self::assertSame(0, $validate->run(), $validate->getOutput().$validate->getErrorOutput());
    }

    /**
     * Returns the version of the package.
     *
     * @return string the content of VERSION
     */
    private function version(): string
    {
        return trim((string) file_get_contents(self::ROOT.'/VERSION'));
    }

    /**
     * Returns the PHP files of the package.
     *
     * @return Finder the files, without dependencies
     */
    private function phpFiles(): Finder
    {
        return (new Finder())->files()->in(self::ROOT)->exclude(['vendor', 'Tests/vendor'])->name('*.php');
    }
}
