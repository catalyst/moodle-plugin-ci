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

use MoodlePluginCI\Command\CleanCommand;
use MoodlePluginCI\Tests\FilesystemTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

class CleanCommandTest extends FilesystemTestCase
{
    private string $pluginDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pluginDir = $this->tempDir . '/plugin';
        foreach ([
            'version.php', 'lib.php', 'README.md', 'composer.json', 'classes/a.php', 'tests/a_test.php', 'vendor/autoload.php',
            '.git/config', '.git/objects/ab/cd', '.github/workflows/ci.yml', '.gitignore', '.gitattributes', '.gitlab-ci.yml', '.travis.yml',
            'docs/notes.md', 'docs/more.md', 'tests/fixtures/data.json',
        ] as $file) {
            $this->dumpFile('plugin/' . $file, 'content');
        }
    }

    private function execute(array $paths = []): CommandTester
    {
        $application = new Application();
        $application->add(new CleanCommand());

        $input = ['plugin' => $this->pluginDir];
        if ([] !== $paths) {
            $input['--delete'] = $paths;
        }

        $commandTester = new CommandTester($application->find('clean'));
        $commandTester->execute($input);

        return $commandTester;
    }

    // Version control and CI configuration go, and everything that belongs in a release stays.
    public function testDeletesTheDefaultPaths(): void
    {
        $commandTester = $this->execute();

        $this->assertSame(0, $commandTester->getStatusCode());
        foreach (CleanCommand::DEFAULT_PATHS as $path) {
            $this->assertFileDoesNotExist($this->pluginDir . '/' . $path);
        }
        foreach (['version.php', 'lib.php', 'README.md', 'composer.json', 'classes/a.php', 'tests/a_test.php', 'vendor/autoload.php', 'docs/notes.md'] as $path) {
            $this->assertFileExists($this->pluginDir . '/' . $path);
        }
        $this->assertStringContainsString('Deleted .github', $commandTester->getDisplay());
        $this->assertStringContainsString('Deleted 6 paths.', $commandTester->getDisplay());
    }

    // The paths of the user replace the default ones.
    public function testGivenPathsReplaceTheDefaults(): void
    {
        $this->execute(['docs', 'tests/fixtures']);

        $this->assertFileDoesNotExist($this->pluginDir . '/docs');
        $this->assertFileDoesNotExist($this->pluginDir . '/tests/fixtures');
        $this->assertFileExists($this->pluginDir . '/tests/a_test.php');
        $this->assertFileExists($this->pluginDir . '/.github/workflows/ci.yml', 'The defaults are not used when paths are given.');
        $this->assertFileExists($this->pluginDir . '/.git/config');
    }

    public function testWildcards(): void
    {
        $this->execute(['.git*', 'docs/*.md']);

        $this->assertFileDoesNotExist($this->pluginDir . '/.gitignore');
        $this->assertFileDoesNotExist($this->pluginDir . '/.gitattributes');
        $this->assertFileDoesNotExist($this->pluginDir . '/.github');
        $this->assertFileDoesNotExist($this->pluginDir . '/.gitlab-ci.yml');
        $this->assertFileDoesNotExist($this->pluginDir . '/docs/notes.md');
        $this->assertDirectoryExists($this->pluginDir . '/docs');
        $this->assertFileExists($this->pluginDir . '/.travis.yml');
    }

    // Only the directory is needed, so it works before a version.php is generated.
    public function testWorksWithoutVersionFile(): void
    {
        $this->fs->remove($this->pluginDir . '/version.php');

        $commandTester = $this->execute();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertFileDoesNotExist($this->pluginDir . '/.github');
    }

    public function testMissingPathsAreSkipped(): void
    {
        $commandTester = $this->execute(['no-such-file', 'docs']);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Deleted 1 path.', $commandTester->getDisplay());
    }

    public function testRunningAgainDeletesNothing(): void
    {
        $this->execute();
        $commandTester = $this->execute();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Deleted 0 paths.', $commandTester->getDisplay());
    }

    /**
     * @dataProvider unsafePathProvider
     */
    public function testPathsThatCouldLeaveThePluginAreRejected(string $path): void
    {
        $this->dumpFile('outside.txt', 'must survive');

        try {
            $this->execute(['docs', $path]);
            $this->fail('Expected an exception.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('inside the plugin', $e->getMessage());
        }

        $this->assertFileExists($this->tempDir . '/outside.txt');
        $this->assertFileExists($this->pluginDir . '/version.php');
    }

    public function unsafePathProvider(): array
    {
        return [
            'parent'           => ['../outside.txt'],
            'nested parent'    => ['docs/../../outside.txt'],
            'absolute'         => ['/etc/hostname'],
            'the plugin'       => ['.'],
            'current dir part' => ['./docs'],
            'empty'            => [''],
            'trailing slash'   => ['docs/'],
        ];
    }

    // A link is deleted, not what it points to, and a link cannot be used to reach outside of the plugin.
    public function testLinksAreNotFollowed(): void
    {
        $this->dumpFile('outside/keep.txt', 'must survive');
        symlink($this->tempDir . '/outside', $this->pluginDir . '/link');

        $this->execute(['link']);
        $this->assertFalse(is_link($this->pluginDir . '/link'));
        $this->assertFileExists($this->tempDir . '/outside/keep.txt');

        symlink($this->tempDir . '/outside', $this->pluginDir . '/link');
        try {
            $this->execute(['link/*']);
            $this->fail('Expected an exception.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('outside of the plugin', $e->getMessage());
        }
        $this->assertFileExists($this->tempDir . '/outside/keep.txt');
    }
}
