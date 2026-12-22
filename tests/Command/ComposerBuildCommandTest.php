<?php

/*
 * This file is part of the Moodle Plugin CI package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * Copyright (c) 2026 Catalyst IT Australia
 * License http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace MoodlePluginCI\Tests\Command;

use MoodlePluginCI\Command\ComposerBuildCommand;
use MoodlePluginCI\Tests\Fake\Process\CallbackExecute;
use MoodlePluginCI\Tests\FilesystemTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

class ComposerBuildCommandTest extends FilesystemTestCase
{
    private const FIXTURES = __DIR__ . '/../Fixture/composer-build';

    private string $pluginDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pluginDir = $this->tempDir . '/plugin';
        $this->dumpFile('plugin/composer.json', file_get_contents(self::FIXTURES . '/composer.json'));
    }

    private function execute(array $input = [], ?CallbackExecute $execute = null): CommandTester
    {
        $command = new ComposerBuildCommand();
        if (null !== $execute) {
            $command->execute = $execute;
        }

        $application = new Application();
        $application->add($command);

        $commandTester = new CommandTester($application->find('composer-build'));
        $commandTester->execute(['plugin' => $this->pluginDir] + $input);

        return $commandTester;
    }

    /**
     * Writes what Composer would install for the example lock file.
     */
    private function installExampleLock(): void
    {
        $lockJson  = file_get_contents(self::FIXTURES . '/composer.lock');
        $installed = [];
        foreach (json_decode($lockJson, true)['packages'] as $package) {
            $this->fs->mkdir($this->pluginDir . '/vendor/' . $package['name']);
            $installed[] = [
                'name'         => $package['name'],
                'version'      => $package['version'],
                'install-path' => '../' . $package['name'],
            ];
        }
        $this->dumpFile('plugin/composer.lock', $lockJson);
        $this->dumpFile('plugin/vendor/composer/installed.json', json_encode(['packages' => $installed]));
    }

    // The version.php is generated, and the plugin provided under its component name.
    public function testGeneratesVersionFileAndProvide(): void
    {
        $commandTester = $this->execute();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertSame(file_get_contents(self::FIXTURES . '/version.php'), file_get_contents($this->pluginDir . '/version.php'));

        $expected = json_decode(file_get_contents(self::FIXTURES . '/composer.json'), true);
        $actual   = json_decode(file_get_contents($this->pluginDir . '/composer.json'), true);
        $this->assertSame(['moodle-plugin/mod_cms' => '20261223.0'], $actual['provide']);
        unset($actual['provide']);
        $this->assertSame($expected, $actual);

        // Without --vendor, nothing is installed.
        $this->assertFileDoesNotExist($this->pluginDir . '/vendor');
        $this->assertFileDoesNotExist($this->pluginDir . '/composer.lock');
        $this->assertFileDoesNotExist($this->pluginDir . '/thirdpartylibs.xml');
    }

    // Running it again over its own output is not a problem, so the dependencies can be added to a built release.
    public function testRunningAgainOverItsOwnOutputIsAllowed(): void
    {
        $this->execute();
        $built = file_get_contents($this->pluginDir . '/composer.json');

        $this->execute();

        $this->assertSame($built, file_get_contents($this->pluginDir . '/composer.json'));
        $this->assertCount(1, json_decode($built, true)['provide']);
    }

    // A version.php that differs is only replaced when --force is given.
    public function testForceReplacesVersionFile(): void
    {
        $this->dumpFile('plugin/version.php', '<?php // Out of date.');

        $this->execute(['--force' => true]);

        $this->assertSame(file_get_contents(self::FIXTURES . '/version.php'), file_get_contents($this->pluginDir . '/version.php'));
    }

    // A hand written version.php is not replaced by accident, and nothing is changed.
    public function testExistingVersionFileIsNotReplaced(): void
    {
        $this->dumpFile('plugin/version.php', '<?php // Hand written.');

        try {
            $this->execute();
            $this->fail('Expected an exception.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('use --force', $e->getMessage());
        }

        $this->assertSame('<?php // Hand written.', file_get_contents($this->pluginDir . '/version.php'));
        $this->assertSame(file_get_contents(self::FIXTURES . '/composer.json'), file_get_contents($this->pluginDir . '/composer.json'));
    }

    public function testMissingComposerJsonThrows(): void
    {
        $this->fs->remove($this->pluginDir . '/composer.json');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No composer.json found');
        $this->execute();
    }

    // Nothing is written when the metadata cannot be converted.
    public function testInvalidMetadataChangesNothing(): void
    {
        $composer = json_decode(file_get_contents(self::FIXTURES . '/composer.json'), true);
        unset($composer['extra']['maturity']);
        $this->dumpFile('plugin/composer.json', json_encode($composer));

        try {
            $this->execute(['--vendor' => true], new CallbackExecute());
            $this->fail('Expected an exception.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('extra.maturity', $e->getMessage());
        }

        $this->assertFileDoesNotExist($this->pluginDir . '/version.php');
        $this->assertSame(json_encode($composer), file_get_contents($this->pluginDir . '/composer.json'));
    }

    // Moodle is dropped from the requirements, then Composer installs from scratch, and the libraries are listed.
    public function testVendorInstallsDependenciesAndListsThem(): void
    {
        $this->dumpFile('plugin/composer.lock', 'stale lock');
        $this->dumpFile('plugin/vendor/stale.txt', 'stale dependency');
        $this->dumpFile('plugin/thirdpartylibs.xml', 'stale libraries');

        $ran            = [];
        $execute        = new CallbackExecute();
        $execute->onRun = function (Process $process) use (&$ran) {
            $ran[] = [$process->getCommandLine(), $process->getWorkingDirectory(), $process->getTimeout()];

            // Composer must see the final composer.json, and start with nothing installed.
            $composer = json_decode(file_get_contents($this->pluginDir . '/composer.json'), true);
            $this->assertArrayNotHasKey('moodle/lms', $composer['require']);
            $this->assertSame('20261223.0', $composer['provide']['moodle-plugin/mod_cms']);
            $this->assertFileDoesNotExist($this->pluginDir . '/composer.lock');
            $this->assertFileDoesNotExist($this->pluginDir . '/vendor/stale.txt');

            $this->installExampleLock();
        };

        $commandTester = $this->execute(['--vendor' => true], $execute);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertCount(1, $ran);
        $this->assertStringContainsString("'composer' 'update' '--no-dev'", $ran[0][0]);
        $this->assertSame($this->pluginDir, $ran[0][1]);
        $this->assertNull($ran[0][2], 'Composer can take a long time, so it must not time out.');

        // The Moodle requirement was still used for the version.php.
        $this->assertSame(file_get_contents(self::FIXTURES . '/version.php'), file_get_contents($this->pluginDir . '/version.php'));
        $this->assertSame(file_get_contents(self::FIXTURES . '/thirdpartylibs.xml'), file_get_contents($this->pluginDir . '/thirdpartylibs.xml'));
        $this->assertStringContainsString('Removed moodle/lms', $commandTester->getDisplay());
    }

    public function testVendorFailsWhenComposerInstallsNothing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Composer did not create');
        $this->execute(['--vendor' => true], new CallbackExecute());
    }

    // Runs with the real Composer, installing from local packages so no network is needed.
    public function testVendorWithComposer(): void
    {
        $composerProcess = new Process(['composer', '--version']);
        $composerProcess->run();
        if (!$composerProcess->isSuccessful()) {
            $this->markTestSkipped('Composer is not available.');
        }

        $composer = json_decode(file_get_contents(self::FIXTURES . '/composer.json'), true);
        unset($composer['require']['symfony/yaml'], $composer['require']['php'], $composer['config']['platform']);
        $composer['require']['fixture/prod'] = '1.0';
        $composer['require-dev']             = ['fixture/dev' => '1.0'];
        $composer['repositories']            = [
            ['type' => 'package', 'package' => ['name' => 'moodle-plugin/mod_example', 'version' => '20261123.0', 'type' => 'metapackage']],
            ['type' => 'package', 'package' => ['name' => 'fixture/dev', 'version' => '1.0.0', 'type' => 'metapackage']],
            ['type' => 'path', 'url' => 'packages/prod', 'options' => ['symlink' => false]],
            ['packagist.org' => false],
        ];
        $this->dumpFile('plugin/composer.json', json_encode($composer));
        $this->dumpFile('plugin/packages/prod/composer.json', json_encode([
            'name'        => 'fixture/prod',
            'version'     => '1.0.0',
            'description' => 'Fixture production library',
            'license'     => 'MIT',
        ]));
        $this->dumpFile('plugin/packages/prod/library.php', '<?php');

        $environment = ['COMPOSER_DISABLE_NETWORK' => '1', 'COMPOSER_HOME' => $this->tempDir . '/composer-home'];
        $previous    = [];
        foreach ($environment as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        try {
            // The release is built first, then the dependencies are added to it.
            foreach ([[], ['--vendor' => true]] as $input) {
                $commandTester = $this->execute($input);
                $this->assertSame(0, $commandTester->getStatusCode(), $commandTester->getDisplay());
            }
        } finally {
            foreach ($previous as $name => $value) {
                putenv(false === $value ? $name : $name . '=' . $value);
            }
        }

        $built = json_decode(file_get_contents($this->pluginDir . '/composer.json'), true);
        $this->assertSame('20261223.0', $built['provide']['moodle-plugin/mod_cms']);
        $this->assertArrayNotHasKey('moodle/lms', $built['require']);
        $this->assertSame(file_get_contents(self::FIXTURES . '/version.php'), file_get_contents($this->pluginDir . '/version.php'));

        $installed = array_column(json_decode(file_get_contents($this->pluginDir . '/vendor/composer/installed.json'), true)['packages'], 'name');
        $this->assertContains('fixture/prod', $installed);
        $this->assertNotContains('fixture/dev', $installed);
        $this->assertFileExists($this->pluginDir . '/vendor/autoload.php');
        $this->assertFileExists($this->pluginDir . '/composer.lock');

        $xml = new \DOMDocument();
        $this->assertTrue($xml->load($this->pluginDir . '/thirdpartylibs.xml'));
        $xpath = new \DOMXPath($xml);
        $this->assertSame(3, $xpath->query('/libraries/library')->length);
        $this->assertSame('vendor/fixture/prod', $xpath->evaluate('string(/libraries/library[name="Fixture production library"]/location)'));
        $this->assertSame(0, $xpath->query('/libraries/library[name="moodle-plugin/mod_example"]/location')->length);
    }
}
