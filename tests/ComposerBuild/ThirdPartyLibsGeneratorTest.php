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

use MoodlePluginCI\ComposerBuild\ThirdPartyLibsGenerator;
use MoodlePluginCI\Tests\FilesystemTestCase;

class ThirdPartyLibsGeneratorTest extends FilesystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Where Composer keeps installed.json, which install paths are relative to.
        $this->fs->mkdir($this->tempDir . '/vendor/composer');
    }

    private function generate(array $lock, array $installed): string
    {
        return (new ThirdPartyLibsGenerator())->generate(json_encode($lock), json_encode($installed), $this->tempDir);
    }

    // The example lock file generates exactly the example thirdpartylibs.xml.
    public function testGeneratesExample(): void
    {
        $lockJson  = file_get_contents(__DIR__ . '/../Fixture/composer-build/composer.lock');
        $installed = ['packages' => []];
        foreach (json_decode($lockJson, true)['packages'] as $package) {
            $this->fs->mkdir($this->tempDir . '/vendor/' . $package['name']);
            $installed['packages'][] = [
                'name'         => $package['name'],
                'version'      => $package['version'],
                'install-path' => '../' . $package['name'],
            ];
        }

        $this->assertSame(
            file_get_contents(__DIR__ . '/../Fixture/composer-build/thirdpartylibs.xml'),
            (new ThirdPartyLibsGenerator())->generate($lockJson, json_encode($installed), $this->tempDir)
        );
    }

    // Every production package is listed where it is really installed, and development packages are not.
    public function testActualPathsAndPackageMetadata(): void
    {
        $this->fs->mkdir($this->tempDir . '/local/example');
        $lock = [
            'packages'     => [
                ['name' => 'example/package', 'version' => 'v1.2.3', 'description' => 'A & B', 'license' => ['MIT', 'BSD-3-Clause']],
                ['name' => 'example/meta', 'version' => '1.0.0', 'type' => 'metapackage'],
            ],
            'packages-dev' => [['name' => 'example/dev', 'version' => '1.0.0']],
        ];
        $installed = ['packages' => [
            ['name' => 'example/package', 'version' => 'v1.2.3', 'install-path' => '../../local/example'],
            ['name' => 'example/meta', 'version' => '1.0.0'],
        ]];

        $xml = new \DOMDocument();
        $this->assertTrue($xml->loadXML($this->generate($lock, $installed)));
        $xpath = new \DOMXPath($xml);

        $this->assertSame('local/example', $xpath->evaluate('string(/libraries/library[1]/location)'));
        $this->assertSame('A & B', $xpath->evaluate('string(/libraries/library[1]/name)'));
        $this->assertSame('MIT OR BSD-3-Clause', $xpath->evaluate('string(/libraries/library[1]/license)'));
        // A metapackage installs no files, so it has no location. Without a license it is Unknown.
        $this->assertSame(0, $xpath->query('/libraries/library[2]/location')->length);
        $this->assertSame('Unknown', $xpath->evaluate('string(/libraries/library[2]/license)'));
        $this->assertSame(0, $xpath->query('/libraries/library[name="example/dev"]')->length);
    }

    public function testInstalledVersionMustMatchTheLock(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not match the lock');
        $this->generate(
            ['packages' => [['name' => 'example/package', 'version' => '1.0']]],
            ['packages' => [['name' => 'example/package', 'version' => '2.0']]]
        );
    }

    public function testInstallPathOutsideThePluginIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('outside the plugin');
        $this->generate(
            ['packages' => [['name' => 'example/package', 'version' => '1.0']]],
            ['packages' => [['name' => 'example/package', 'version' => '1.0', 'install-path' => '../../..']]]
        );
    }
}
