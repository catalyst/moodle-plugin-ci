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

namespace MoodlePluginCI\ComposerBuild;

/**
 * Generates a version.php from the Composer metadata of a plugin.
 */
class VersionFileGenerator
{
    /**
     * First release of each Moodle branch, as used for $plugin->requires.
     *
     * Branches missing from here are not supported yet.
     */
    private const MOODLE_BUILDS = [
        '4.1' => 2022112800,
        '4.2' => 2023042400,
        '4.3' => 2023100900,
        '4.4' => 2024042200,
        '4.5' => 2024100700,
        '5.0' => 2025041400,
        '5.3' => 2026081800,
    ];

    /** The Composer package that states which Moodle branches are supported. */
    public const MOODLE_PACKAGE = 'moodle/lms';

    /**
     * @throws \InvalidArgumentException when the metadata cannot be converted
     */
    public function generate(ComposerManifest $manifest): string
    {
        $data      = $manifest->getData();
        $component = $manifest->getComponent();

        $copyright = $data['extra']['copyright'] ?? null;
        if (!is_string($copyright) || '' === $copyright || $this->breaksComment($copyright)) {
            throw new \InvalidArgumentException('A single-line extra.copyright is required.');
        }

        $maturity = $data['extra']['maturity'] ?? null;
        if (!is_string($maturity) || !in_array($maturity, ['alpha', 'beta', 'rc', 'stable'], true)) {
            throw new \InvalidArgumentException('extra.maturity must be alpha, beta, rc or stable.');
        }

        $require = $data['require'] ?? null;
        if (!is_array($require)) {
            throw new \InvalidArgumentException('require.' . self::MOODLE_PACKAGE . ' must have the form >= X.Y <= X.Y.');
        }
        [$minimum, $maximum] = $this->moodleRange($require);

        $template = file_get_contents(__DIR__ . '/../../res/template/version.php.txt');
        if (false === $template) {
            throw new \RuntimeException('Could not read the version.php template.');
        }

        return strtr($template, [
            '{{name}}'              => $manifest->getInstallerName(),
            '{{component}}'         => $component,
            '{{authors}}'           => implode("\n", $this->authorLines($data['authors'] ?? null)),
            '{{copyright}}'         => $copyright,
            '{{version}}'           => $manifest->getMoodleVersion(),
            '{{requires}}'          => (string) self::MOODLE_BUILDS[$minimum],
            '{{supported_min}}'     => (string) $this->branchNumber($minimum),
            '{{supported_max}}'     => (string) $this->branchNumber($maximum),
            '{{component_literal}}' => var_export($component, true),
            '{{maturity}}'          => strtoupper($maturity),
            '{{dependencies}}'      => $this->dependencies($require),
        ]);
    }

    /**
     * Whether a value cannot be written inside a single-line doc comment.
     */
    private function breaksComment(string $value): bool
    {
        return (bool) preg_match('/[\r\n]|\*\//', $value);
    }

    /**
     * @param mixed $authors
     *
     * @return string[]
     */
    private function authorLines($authors): array
    {
        if (!is_array($authors) || [] === $authors || array_keys($authors) !== range(0, count($authors) - 1)) {
            throw new \InvalidArgumentException('At least one author is required.');
        }

        $lines = [];
        foreach ($authors as $author) {
            $name  = is_array($author) ? ($author['name'] ?? null) : null;
            $email = is_array($author) ? ($author['email'] ?? null) : null;
            if (!is_string($name) || '' === $name || $this->breaksComment($name)
                || !is_string($email) || '' === $email || $this->breaksComment($email)) {
                throw new \InvalidArgumentException('Each author must have a single-line name and email.');
            }
            $lines[] = " * @author      $name<$email>";
        }

        return $lines;
    }

    /**
     * The first and last Moodle branch the plugin supports, e.g. [4.5, 5.3].
     *
     * @param array<string, mixed> $require
     *
     * @return string[]
     */
    private function moodleRange(array $require): array
    {
        $constraint = $require[self::MOODLE_PACKAGE] ?? null;
        if (!is_string($constraint) || !preg_match('/^>=\s*(\d+\.\d+)\s+<=\s*(\d+\.\d+)$/D', trim($constraint), $range)) {
            throw new \InvalidArgumentException('require.' . self::MOODLE_PACKAGE . ' must have the form >= X.Y <= X.Y.');
        }

        [, $minimum, $maximum] = $range;
        if (!isset(self::MOODLE_BUILDS[$minimum], self::MOODLE_BUILDS[$maximum])) {
            throw new \InvalidArgumentException("Unsupported Moodle version range: $minimum to $maximum.");
        }
        if (version_compare($minimum, $maximum, '>')) {
            throw new \InvalidArgumentException('The minimum Moodle version must not exceed the maximum.');
        }

        return [$minimum, $maximum];
    }

    /**
     * The branch number used by $plugin->supported, e.g. 5.3 is 503.
     */
    private function branchNumber(string $branch): int
    {
        [$major, $minor] = explode('.', $branch);

        return (int) $major * 100 + (int) $minor;
    }

    /**
     * The $plugin->dependencies array, from the requirements on Moodle plugins.
     *
     * Any version constraint is treated as a minimum version, because that is all Moodle can express.
     *
     * @param array<string, mixed> $require
     */
    private function dependencies(array $require): string
    {
        $lines = [];
        foreach ($require as $package => $constraint) {
            $package = (string) $package;
            if (0 !== strpos($package, ComposerManifest::PLUGIN_PACKAGE_PREFIX)) {
                continue;
            }

            $dependency = substr($package, strlen(ComposerManifest::PLUGIN_PACKAGE_PREFIX));
            if (!preg_match('/^[a-z][a-z0-9_]*_[a-z][a-z0-9_]*$/D', $dependency) || !is_string($constraint)) {
                throw new \InvalidArgumentException("Invalid Moodle plugin dependency: $package.");
            }

            if ('*' === trim($constraint)) {
                $minimum = 'ANY_VERSION';
            } elseif (preg_match('/^(?:\^|~|>=|<=|>|<|=)?\s*(\d{8}\.(?:0|[1-9]\d?)(?:\.(?:0|[1-9]\d?))?)$/D', trim($constraint), $match)) {
                $minimum = ComposerManifest::toMoodleVersion($match[1]);
            } else {
                throw new \InvalidArgumentException("Unsupported version constraint for $package: $constraint.");
            }

            $lines[] = '    ' . var_export($dependency, true) . ' =>  ' . $minimum;
        }

        return [] === $lines ? '[]' : "[\n" . implode(",\n", $lines) . "\n]";
    }
}
