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

namespace MoodlePluginCI\Command;

use MoodlePluginCI\ComposerBuild\ComposerManifest;
use MoodlePluginCI\ComposerBuild\ThirdPartyLibsGenerator;
use MoodlePluginCI\ComposerBuild\VersionFileGenerator;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Build a release of a plugin that is defined by its composer.json.
 */
class ComposerBuildCommand extends AbstractPluginCommand
{
    use ExecuteTrait;

    /**
     * The exit code when composer.lock is missing, or cannot install what composer.json requires. It is made again with
     * --update-lock.
     */
    public const EXIT_LOCK = 3;

    protected function configure(): void
    {
        parent::configure();

        $this->setName('composer-build')
            ->setDescription('Generate version.php from composer.json, and optionally add the production dependencies')
            ->setHelp('Generates <comment>version.php</comment> from the metadata in <comment>composer.json</comment>, and adds the plugin as '
                . '<comment>moodle-plugin/COMPONENT</comment> to its <comment>provide</comment> section, at the plugin version. '
                . 'With <comment>--vendor</comment> it also installs the production dependencies that are locked in <comment>composer.lock</comment> '
                . 'into <comment>vendor/</comment>, with <comment>composer install</comment>, and writes a <comment>thirdpartylibs.xml</comment> that lists '
                . 'the packages. The locked versions are always the ones that are installed. The lock only gets its hash made again, as that changes '
                . 'with every version of the plugin. An existing <comment>vendor/</comment> and <comment>thirdpartylibs.xml</comment> are replaced. '
                . 'When there is no <comment>composer.lock</comment>, or it cannot install what <comment>composer.json</comment> requires, '
                . 'the command stops with the exit code ' . self::EXIT_LOCK . '. Make a new lock with <comment>--update-lock</comment>, which resolves '
                . 'the dependencies afresh with <comment>composer update</comment>, so it is the only way that versions change. '
                . 'The <comment>' . VersionFileGenerator::MOODLE_PACKAGE . '</comment> requirement only describes the supported Moodle branches, '
                . 'so with <comment>--vendor</comment> it is removed from <comment>composer.json</comment> rather than installed, and the lock is of the '
                . 'file without it. '
                . 'The plugin directory is modified in place, so run it on a copy of the plugin when building a release. '
                . 'An existing <comment>version.php</comment> is only replaced when <comment>--force</comment> is given, '
                . 'unless it is the same as the generated one.')
            ->addOption('vendor', null, InputOption::VALUE_NONE, 'Also install the production dependencies that are locked in composer.lock, with a thirdpartylibs.xml')
            ->addOption('update-lock', null, InputOption::VALUE_NONE, 'Resolve the dependencies afresh and write a new composer.lock, instead of installing the locked ones. Implies --vendor')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Replace an existing version.php that differs from the generated one');
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);
        $this->initializeExecute($output, $this->getHelper('process'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $updateLock = (bool) $input->getOption('update-lock');
        $vendor     = $updateLock || (bool) $input->getOption('vendor');
        $output->writeln('<bg=green;fg=white;> RUN </> <fg=blue>Building the plugin release</>');

        $directory    = $this->plugin->directory;
        $composerFile = $directory . '/composer.json';
        $versionFile  = $directory . '/version.php';
        foreach (['composer.json', 'version.php', 'composer.lock', 'thirdpartylibs.xml'] as $file) {
            if (is_link($directory . '/' . $file)) {
                throw new \InvalidArgumentException(sprintf('%s/%s must not be a symlink.', $directory, $file));
            }
        }
        if (!is_file($composerFile)) {
            throw new \InvalidArgumentException(sprintf('No composer.json found: %s', $composerFile));
        }

        $manifest = new ComposerManifest((string) file_get_contents($composerFile));
        $version  = (new VersionFileGenerator())->generate($manifest);
        $manifest->addProvide();

        // Running again, e.g. to add the dependencies to a release that was built before, generates the same file.
        if (is_file($versionFile) && !$input->getOption('force') && $version !== file_get_contents($versionFile)) {
            throw new \InvalidArgumentException(sprintf('%s already exists, use --force to replace it.', $versionFile));
        }

        $files = new Filesystem();
        $files->dumpFile($versionFile, $version);
        $output->writeln(sprintf(
            '<info>Generated version.php for %s version %s, and provided %s%s in composer.json.</info>',
            $manifest->getComponent(),
            $manifest->getMoodleVersion(),
            ComposerManifest::PLUGIN_PACKAGE_PREFIX,
            $manifest->getComponent()
        ));

        // The version.php above needed the Moodle requirement. Moodle itself is not something to install into the
        // plugin, and the lock has to match composer.json.
        $withMoodle = $manifest->toJson();
        if ($vendor && $manifest->removeRequire(VersionFileGenerator::MOODLE_PACKAGE)) {
            $output->writeln(sprintf('<info>Removed %s from composer.json, it is not installed.</info>', VersionFileGenerator::MOODLE_PACKAGE));
        }
        $files->dumpFile($composerFile, $manifest->toJson());

        if ($vendor) {
            try {
                $this->addVendor($directory, $files, $output, $updateLock);
            } catch (\RuntimeException $e) {
                // Without a good lock the command is run again with --update-lock, which needs the Moodle requirement.
                if (self::EXIT_LOCK === $e->getCode()) {
                    $files->dumpFile($composerFile, $withMoodle);
                }

                throw $e;
            }
        }

        return 0;
    }

    /**
     * Install the production dependencies, and list them in thirdpartylibs.xml.
     *
     * @throws \RuntimeException with the code EXIT_LOCK, when composer.lock is missing or cannot install composer.json
     */
    private function addVendor(string $directory, Filesystem $files, OutputInterface $output, bool $updateLock): void
    {
        $lockFile = $directory . '/composer.lock';
        $files->remove($directory . '/vendor');

        if ($updateLock) {
            $files->remove($lockFile);
            $this->composer($directory, ['update', '--no-dev', '--no-scripts', '--no-interaction', '--no-progress', '--prefer-dist'], 'Composer failed to resolve the dependencies.');
        } else {
            if (!is_file($lockFile)) {
                throw new \RuntimeException(sprintf('There is no composer.lock in %s. Make one with --update-lock.', $directory), self::EXIT_LOCK);
            }

            // The hash of the lock is of the version and the provide section too, so it changes with every version of the
            // plugin. Making it again keeps the locked packages, and installing fails when they are not enough.
            $this->composer($directory, ['update', '--lock', '--no-interaction', '--no-progress'], 'Composer failed to update the hash of composer.lock.');
            $process = $this->execute->passThroughProcess(new Process(
                ['composer', 'install', '--no-dev', '--no-scripts', '--no-interaction', '--no-progress', '--prefer-dist'],
                $directory,
                null,
                null,
                null
            ));
            if (!$process->isSuccessful()) {
                throw new \RuntimeException('Composer cannot install the dependencies from composer.lock. Make a new one with --update-lock.', self::EXIT_LOCK);
            }
        }

        $installedFile = $directory . '/vendor/composer/installed.json';
        foreach ([$lockFile, $installedFile] as $file) {
            if (!is_file($file)) {
                throw new \RuntimeException(sprintf('Composer did not create %s.', $file));
            }
        }

        $files->dumpFile($directory . '/thirdpartylibs.xml', (new ThirdPartyLibsGenerator())->generate(
            (string) file_get_contents($lockFile),
            (string) file_get_contents($installedFile),
            $directory
        ));

        $output->writeln($updateLock
            ? '<info>Resolved the dependencies and installed them, and generated composer.lock and thirdpartylibs.xml.</info>'
            : '<info>Installed the locked dependencies, and generated thirdpartylibs.xml.</info>');
    }

    /**
     * @param string[] $arguments
     */
    private function composer(string $directory, array $arguments, string $error): void
    {
        $process = $this->execute->passThroughProcess(new Process(array_merge(['composer'], $arguments), $directory, null, null, null));
        if (!$process->isSuccessful()) {
            throw new \RuntimeException($error);
        }
    }
}
