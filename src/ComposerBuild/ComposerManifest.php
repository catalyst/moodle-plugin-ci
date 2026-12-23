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
 * The composer.json of a plugin that is built from Composer metadata.
 *
 * Reads are done on an associative array, while edits are done on the object form, so empty JSON objects
 * (e.g. an empty "config" section) survive being written back.
 */
class ComposerManifest
{
    /** Prefix of the virtual packages that stand for Moodle plugins. */
    public const PLUGIN_PACKAGE_PREFIX = 'moodle-plugin/';

    private \stdClass $object;
    private array $data;

    /**
     * @param string $json the contents of composer.json
     *
     * @throws \InvalidArgumentException when the JSON is invalid
     */
    public function __construct(string $json)
    {
        try {
            $object = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            $data   = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('composer.json is not valid JSON: ' . $e->getMessage(), 0, $e);
        }

        if (!$object instanceof \stdClass || !is_array($data)) {
            throw new \InvalidArgumentException('composer.json must contain a JSON object.');
        }

        $this->object = $object;
        $this->data   = $data;
    }

    /**
     * The decoded composer.json.
     *
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * Converts a Composer version (YYYYMMDD.XX[.YY]) to the form used by version.php (YYYYMMDDXX[.YY]).
     *
     * Moodle compares the version as a number, so XX and YY are always 2 digits (20261223.9.2 is 2026122309.02), which
     * Composer cannot write because it does not allow leading zeros. Leading zeros are rejected, so each Composer version
     * is only one Moodle version.
     *
     * @throws \InvalidArgumentException
     */
    public static function toMoodleVersion(string $version): string
    {
        if (!preg_match('/^(\d{8})\.(0|[1-9]\d?)(?:\.(0|[1-9]\d?))?$/D', $version, $parts)) {
            throw new \InvalidArgumentException('Composer version must have the form YYYYMMDD.XX[.YY], without leading zeros in XX and YY.');
        }

        $result = $parts[1] . str_pad($parts[2], 2, '0', STR_PAD_LEFT);

        return isset($parts[3]) ? $result . '.' . str_pad($parts[3], 2, '0', STR_PAD_LEFT) : $result;
    }

    /**
     * The plugin version as written in composer.json.
     *
     * @throws \InvalidArgumentException
     */
    public function getVersion(): string
    {
        $version = $this->data['version'] ?? null;
        if (!is_string($version)) {
            throw new \InvalidArgumentException('Composer version must have the form YYYYMMDD.XX[.YY], without leading zeros in XX and YY.');
        }
        self::toMoodleVersion($version);

        return $version;
    }

    /**
     * The plugin version in the form used by version.php.
     *
     * @throws \InvalidArgumentException
     */
    public function getMoodleVersion(): string
    {
        return self::toMoodleVersion($this->getVersion());
    }

    /**
     * The name of the plugin without its type, from the Composer installer name (e.g. "cms").
     *
     * @throws \InvalidArgumentException
     */
    public function getInstallerName(): string
    {
        $extra = $this->data['extra'] ?? null;
        $name  = is_array($extra) ? ($extra['installer-name'] ?? null) : null;
        if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]*$/D', $name)) {
            throw new \InvalidArgumentException('A valid extra.installer-name is required.');
        }

        return $name;
    }

    /**
     * The Moodle component, built from the package type and the installer name (e.g. "mod_cms").
     *
     * @throws \InvalidArgumentException
     */
    public function getComponent(): string
    {
        $type = $this->data['type'] ?? null;
        if (!is_string($type) || !preg_match('/^moodle-([a-z][a-z0-9_]*)$/D', $type, $parts)) {
            throw new \InvalidArgumentException('A Moodle plugin type (moodle-*) is required.');
        }

        return $parts[1] . '_' . $this->getInstallerName();
    }

    /**
     * Declares the plugin as the virtual package moodle-plugin/COMPONENT at the plugin version.
     *
     * Packages that require the plugin by that name are then satisfied by this one.
     *
     * @throws \InvalidArgumentException
     */
    public function addProvide(): void
    {
        $package = self::PLUGIN_PACKAGE_PREFIX . $this->getComponent();
        $version = $this->getVersion();

        if (property_exists($this->object, 'provide') && !$this->object->provide instanceof \stdClass) {
            throw new \InvalidArgumentException('Composer provide must be an object.');
        }

        if (!isset($this->object->provide)) {
            $this->object->provide = new \stdClass();
        }
        $this->object->provide->{$package} = $version;
        $this->data['provide'][$package]   = $version;
    }

    /**
     * Removes a package from "require".
     *
     * @return bool whether the package was required
     */
    public function removeRequire(string $package): bool
    {
        if (!isset($this->object->require) || !$this->object->require instanceof \stdClass
            || !property_exists($this->object->require, $package)) {
            return false;
        }

        unset($this->object->require->{$package}, $this->data['require'][$package]);
        if ([] === get_object_vars($this->object->require)) {
            unset($this->object->require, $this->data['require']);
        }

        return true;
    }

    /**
     * The composer.json contents, including any edits.
     */
    public function toJson(): string
    {
        return json_encode($this->object, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
