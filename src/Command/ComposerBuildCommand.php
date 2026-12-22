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

    protected function configure(): void
    {
        parent::configure();

        $this->setName('composer-build')
            ->setDescription('Generate version.php from composer.json, and optionally add the production dependencies')
            ->setHelp('Generates <comment>version.php</comment> from the metadata in <comment>composer.json</comment>, and adds the plugin as '
                . '<comment>moodle-plugin/COMPONENT</comment> to its <comment>provide</comment> section, at the plugin version. '
                . 'With <comment>--vendor</comment> it also resolves the production dependencies afresh, installs them into <comment>vendor/</comment>, '
                . 'and writes the resulting <comment>composer.lock</comment>, and a <comment>thirdpartylibs.xml</comment> that lists the packages. '
                . 'An existing <comment>composer.lock</comment>, <comment>vendor/</comment> and <comment>thirdpartylibs.xml</comment> are then replaced. '
                . 'The <comment>' . VersionFileGenerator::MOODLE_PACKAGE . '</comment> requirement only describes the supported Moodle branches, '
                . 'so with <comment>--vendor</comment> it is removed from <comment>composer.json</comment> rather than installed. '
                . 'The plugin directory is modified in place, so run it on a copy of the plugin when building a release. '
                . 'An existing <comment>version.php</comment> is only replaced when <comment>--force</comment> is given, '
                . 'unless it is the same as the generated one.')
            ->addOption('vendor', null, InputOption::VALUE_NONE, 'Also install the production dependencies, with a composer.lock and thirdpartylibs.xml')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Replace an existing version.php that differs from the generated one');
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);
        $this->initializeExecute($output, $this->getHelper('process'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $vendor = (bool) $input->getOption('vendor');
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
        if ($vendor && $manifest->removeRequire(VersionFileGenerator::MOODLE_PACKAGE)) {
            $output->writeln(sprintf('<info>Removed %s from composer.json, it is not installed.</info>', VersionFileGenerator::MOODLE_PACKAGE));
        }
        $files->dumpFile($composerFile, $manifest->toJson());

        if ($vendor) {
            $this->addVendor($directory, $files, $output);
        }

        return 0;
    }

    /**
     * Install the production dependencies from scratch, and list them in thirdpartylibs.xml.
     */
    private function addVendor(string $directory, Filesystem $files, OutputInterface $output): void
    {
        $files->remove([$directory . '/composer.lock', $directory . '/vendor']);

        $cmd     = ['composer', 'update', '--no-dev', '--no-scripts', '--no-interaction', '--no-progress', '--prefer-dist'];
        $process = $this->execute->passThroughProcess(new Process($cmd, $directory, null, null, null));
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('Composer failed to install the dependencies.');
        }

        $lockFile      = $directory . '/composer.lock';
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

        $output->writeln('<info>Installed the dependencies, and generated composer.lock and thirdpartylibs.xml.</info>');
    }
}
