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
 * Generates a thirdpartylibs.xml from the production packages of a composer.lock.
 */
class ThirdPartyLibsGenerator
{
    /**
     * @param string $lockJson      the contents of composer.lock
     * @param string $installedJson the contents of vendor/composer/installed.json
     * @param string $pluginDir     the plugin the packages are installed into
     *
     * @throws \InvalidArgumentException when the packages are inconsistent, or not installed inside the plugin
     */
    public function generate(string $lockJson, string $installedJson, string $pluginDir): string
    {
        $lock      = $this->decode($lockJson, 'composer.lock');
        $installed = $this->decode($installedJson, 'installed.json');

        $root = realpath($pluginDir);
        if (false === $root || !is_dir($root)) {
            throw new \InvalidArgumentException("Invalid plugin directory: $pluginDir.");
        }

        $installedByName = [];
        foreach ($installed['packages'] as $package) {
            if (!is_array($package) || !isset($package['name']) || !is_string($package['name']) || isset($installedByName[$package['name']])) {
                throw new \InvalidArgumentException('Invalid or duplicate installed package name.');
            }
            $installedByName[$package['name']] = $package;
        }

        $xml               = new \DOMDocument('1.0');
        $xml->formatOutput = true;
        $libraries         = $xml->appendChild($xml->createElement('libraries'));

        foreach ($lock['packages'] as $package) {
            if (!is_array($package) || !isset($package['name'], $package['version'])
                || !is_string($package['name']) || '' === $package['name']
                || !is_string($package['version']) || '' === $package['version']) {
                throw new \InvalidArgumentException('Each locked package must have a name and version.');
            }

            $name             = $package['name'];
            $installedPackage = $installedByName[$name] ?? null;
            if (null === $installedPackage || ($installedPackage['version'] ?? null) !== $package['version']) {
                throw new \InvalidArgumentException("Installed package does not match the lock: $name.");
            }

            $description = $package['description'] ?? $name;
            $licenses    = $package['license'] ?? [];
            if (!is_string($description) || '' === $description) {
                throw new \InvalidArgumentException("Invalid description for $name.");
            }
            if (!is_array($licenses) || array_filter($licenses, static function ($license) {
                return !is_string($license) || '' === $license;
            })) {
                throw new \InvalidArgumentException("Invalid license metadata for $name.");
            }

            $library = $libraries->appendChild($xml->createElement('library'));
            // A metapackage installs no files, so it has no location.
            if ('metapackage' !== ($package['type'] ?? 'library')) {
                $this->append($xml, $library, 'location', $this->installPath($name, $installedPackage, $root));
            }
            $this->append($xml, $library, 'name', $description);
            $this->append($xml, $library, 'version', $package['version']);
            $this->append($xml, $library, 'license', [] === $licenses ? 'Unknown' : implode(' OR ', $licenses));
            $this->append($xml, $library, 'licenseversion', '');
        }

        $composer = $libraries->appendChild($xml->createElement('library'));
        $this->append($xml, $composer, 'location', 'vendor/composer');
        $this->append($xml, $composer, 'location', 'vendor/autoload.php');
        $this->append($xml, $composer, 'name', 'Dependency Manager');
        $this->append($xml, $composer, 'version', '');
        $this->append($xml, $composer, 'license', 'MIT');
        $this->append($xml, $composer, 'licenseversion', '');

        $result = $xml->saveXML();
        if (false === $result) {
            throw new \RuntimeException('Could not serialize the third party library metadata.');
        }

        return $result;
    }

    /**
     * @return array{packages: array}
     */
    private function decode(string $json, string $description): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException("$description is not valid JSON: " . $e->getMessage(), 0, $e);
        }

        if (!is_array($data) || !isset($data['packages']) || !is_array($data['packages'])) {
            throw new \InvalidArgumentException("Invalid $description: no packages.");
        }

        return $data;
    }

    /**
     * Where a package is really installed, relative to the plugin.
     */
    private function installPath(string $name, array $installed, string $root): string
    {
        $installPath = $installed['install-path'] ?? null;
        if (!is_string($installPath) || '' === $installPath) {
            throw new \InvalidArgumentException("Missing install path for $name.");
        }

        // Install paths are relative to vendor/composer, where installed.json lives.
        $path = realpath('/' === $installPath[0] ? $installPath : "$root/vendor/composer/$installPath");
        if (false === $path || 0 !== strpos($path, "$root/")) {
            throw new \InvalidArgumentException("Install path for $name is missing or outside the plugin.");
        }

        return substr($path, strlen($root) + 1);
    }

    private function append(\DOMDocument $xml, \DOMNode $parent, string $name, string $value): void
    {
        // Characters XML cannot hold would make DOMDocument drop or mangle the value.
        if (preg_match('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $value) !== 0) {
            throw new \InvalidArgumentException("Invalid XML characters in $name.");
        }

        $element = $parent->appendChild($xml->createElement($name));
        if ('' !== $value) {
            $element->appendChild($xml->createTextNode($value));
        }
    }
}
