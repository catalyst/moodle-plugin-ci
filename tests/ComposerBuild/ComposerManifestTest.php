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

namespace MoodlePluginCI\Tests\ComposerBuild;

use MoodlePluginCI\ComposerBuild\ComposerManifest;

class ComposerManifestTest extends \PHPUnit\Framework\TestCase
{
    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../Fixture/composer-build/composer.json'), true);
    }

    private function manifest(array $composer): ComposerManifest
    {
        return new ComposerManifest(json_encode($composer));
    }

    public function testComponentAndVersions(): void
    {
        $manifest = new ComposerManifest(file_get_contents(__DIR__ . '/../Fixture/composer-build/composer.json'));

        $this->assertSame('mod_cms', $manifest->getComponent());
        $this->assertSame('cms', $manifest->getInstallerName());
        $this->assertSame('20261223.0', $manifest->getVersion());
        $this->assertSame('2026122300', $manifest->getMoodleVersion());
    }

    /**
     * @dataProvider invalidVersionProvider
     *
     * @param mixed $version
     */
    public function testInvalidVersionIsRejected($version): void
    {
        $composer = $this->fixture();
        if (null === $version) {
            unset($composer['version']);
        } else {
            $composer['version'] = $version;
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->manifest($composer)->getVersion();
    }

    public function invalidVersionProvider(): array
    {
        return [
            'missing'                   => [null],
            'semantic version'          => ['1.2.3'],
            'date without increment'    => ['20261223'],
            'increment of three digits' => ['20261223.100'],
            'leading zero in XX'        => ['20261223.09'],
            'leading zero in YY'        => ['20261223.9.02'],
            'four parts'                => ['20261223.9.2.1'],
        ];
    }

    public function testInvalidJsonIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not valid JSON');
        new ComposerManifest('{');
    }

    // The plugin is provided under its component name, keeping everything else in the file.
    public function testAddProvidePreservesTheRestOfTheFile(): void
    {
        $composer             = $this->fixture();
        $composer['provide']  = ['other/package' => '1.0'];
        $json                 = json_encode($composer);
        $json                 = str_replace('"platform":{"php":"8.4"}', '"platform":{"php":"8.4"},"empty":{}', $json);

        $manifest = new ComposerManifest($json);
        $manifest->addProvide();
        $updated = json_decode($manifest->toJson());

        $this->assertSame('20261223.0', $updated->provide->{'moodle-plugin/mod_cms'});
        $this->assertSame('1.0', $updated->provide->{'other/package'});
        $this->assertInstanceOf(\stdClass::class, $updated->config->empty);
        $this->assertSame('catalyst/moodle-mod_cms', $updated->name);
    }

    public function testAddProvideCreatesTheSection(): void
    {
        $manifest = new ComposerManifest(file_get_contents(__DIR__ . '/../Fixture/composer-build/composer.json'));
        $manifest->addProvide();

        $this->assertSame(['moodle-plugin/mod_cms' => '20261223.0'], $manifest->getData()['provide']);
        $this->assertSame(
            ['moodle-plugin/mod_cms' => '20261223.0'],
            json_decode($manifest->toJson(), true)['provide']
        );
    }

    public function testInvalidProvideSectionIsRejected(): void
    {
        $composer             = $this->fixture();
        $composer['provide']  = null;

        $this->expectException(\InvalidArgumentException::class);
        $this->manifest($composer)->addProvide();
    }

    public function testRemoveRequire(): void
    {
        $manifest = $this->manifest($this->fixture());

        $this->assertTrue($manifest->removeRequire('moodle/lms'));
        $this->assertFalse($manifest->removeRequire('moodle/lms'));
        $this->assertFalse(property_exists(json_decode($manifest->toJson())->require, 'moodle/lms'));
        $this->assertSame('>=8.4', json_decode($manifest->toJson())->require->php);
    }

    public function testRemoveLastRequireDropsTheSection(): void
    {
        $composer            = $this->fixture();
        $composer['require'] = ['moodle/lms' => '>= 5.3 <= 5.3'];
        $manifest            = $this->manifest($composer);

        $manifest->removeRequire('moodle/lms');

        $this->assertArrayNotHasKey('require', json_decode($manifest->toJson(), true));
    }
}
