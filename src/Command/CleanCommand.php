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

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Delete files that are only useful for developing a plugin, so they are not in a release of it.
 */
class CleanCommand extends AbstractPluginCommand
{
    /**
     * What is deleted when no paths are given: version control and CI configuration.
     *
     * @var string[]
     */
    public const DEFAULT_PATHS = [
        '.git',
        '.github',
        '.gitlab-ci.yml',
        '.gitignore',
        '.gitattributes',
        '.travis.yml',
    ];

    protected function configure(): void
    {
        parent::configure();

        $this->setName('clean')
            ->setDescription('Delete development files from a plugin, such as its version control and CI configuration')
            ->setHelp('Deletes files and directories from the plugin, so they are not in a release of it. By default these are: '
                . '<comment>' . implode(', ', self::DEFAULT_PATHS) . '</comment>. '
                . 'Give <comment>--delete</comment> to say what to delete instead, which replaces the default. '
                . 'Paths are relative to the plugin, and may use the wildcards <comment>*</comment> and <comment>?</comment>. '
                . 'Nothing outside of the plugin is ever deleted, and a path that does not exist is skipped. '
                . 'The plugin directory is modified in place, so run it on a copy of the plugin when building a release.')
            ->addOption('delete', 'd', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A path in the plugin to delete, instead of the default paths. Can be given many times.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Not outputHeading(), which needs the component from version.php: a plugin that is built from its
        // composer.json has no version.php yet.
        $output->writeln('<bg=green;fg=white;> RUN </> <fg=blue>Cleaning the plugin</>');

        $paths = $input->getOption('delete');
        if ([] === $paths) {
            $paths = self::DEFAULT_PATHS;
        }

        $directory = $this->plugin->directory;
        $files     = new Filesystem();
        $deleted   = 0;
        foreach ($paths as $path) {
            foreach ($this->find($directory, (string) $path) as $match) {
                $files->remove($match);
                $output->writeln(sprintf('Deleted %s', substr($match, strlen($directory) + 1)));
                ++$deleted;
            }
        }

        $output->writeln(sprintf('<info>Deleted %d path%s.</info>', $deleted, 1 === $deleted ? '' : 's'));

        return 0;
    }

    /**
     * The paths in the plugin that match a path of the user.
     *
     * @throws \InvalidArgumentException when the path could be outside the plugin, or is the plugin itself
     *
     * @return string[] absolute paths, which are all inside the plugin
     */
    private function find(string $directory, string $path): array
    {
        $segments = explode('/', $path);
        if ('' === $path || '/' === $path[0] || false !== strpos($path, "\0") || array_intersect($segments, ['..', '.', ''])) {
            throw new \InvalidArgumentException(sprintf('Cannot delete "%s", it must be a path inside the plugin without "." or ".." parts.', $path));
        }

        $matches = [];
        foreach (glob($directory . '/' . $path, GLOB_NOSORT) ?: [] as $match) {
            // The parent is resolved, so a link to somewhere else cannot lead out of the plugin. The match itself is
            // not, so a link inside the plugin is deleted instead of what it links to.
            $parent = realpath(dirname($match));
            if (false === $parent || ($parent !== $directory && 0 !== strpos($parent, $directory . '/'))) {
                throw new \InvalidArgumentException(sprintf('Cannot delete "%s", it is outside of the plugin.', $path));
            }
            $matches[] = $parent . '/' . basename($match);
        }

        return $matches;
    }
}
