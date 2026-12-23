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
use MoodlePluginCI\ComposerBuild\VersionFileGenerator;

class VersionFileGeneratorTest extends \PHPUnit\Framework\TestCase
{
    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../Fixture/composer-build/composer.json'), true);
    }

    private function generate(array $composer): string
    {
        return (new VersionFileGenerator())->generate(new ComposerManifest(json_encode($composer)));
    }

    // The example composer.json generates exactly the example version.php.
    public function testGeneratesExample(): void
    {
        $manifest = new ComposerManifest(file_get_contents(__DIR__ . '/../Fixture/composer-build/composer.json'));

        $this->assertSame(
            file_get_contents(__DIR__ . '/../Fixture/composer-build/version.php'),
            (new VersionFileGenerator())->generate($manifest)
        );
    }

    public function testVersionAndMultipleAuthors(): void
    {
        $composer              = $this->fixture();
        $composer['version']   = '20261223.9.2';
        $composer['authors'][] = ['name' => 'Another Author', 'email' => 'another@example.com'];

        $version = $this->generate($composer);

        $this->assertStringContainsString('$plugin->version = 2026122309.02;', $version);
        $this->assertStringContainsString(' * @author      Another Author<another@example.com>', $version);
    }

    // Moodle compares the version as a number, so the last part is always 2 digits: .2 is .02, which is below .10.
    public function testLastPartOfTheVersionHasTwoDigits(): void
    {
        $composer = $this->fixture();
        foreach (['20261223.0' => '2026122300', '20261223.12' => '2026122312', '20261223.9.0' => '2026122309.00', '20261223.9.10' => '2026122309.10'] as $input => $expected) {
            $composer['version'] = $input;

            $this->assertStringContainsString('$plugin->version = ' . $expected . ';', $this->generate($composer), $input);
            $this->assertStringContainsString('$plugin->release = ' . $expected . ';', $this->generate($composer), $input);
        }
    }

    public function testMoodleRange(): void
    {
        $composer                          = $this->fixture();
        $composer['require']['moodle/lms'] = '>= 4.5 <= 5.3';

        $version = $this->generate($composer);

        $this->assertStringContainsString('$plugin->requires = 2024100700;', $version);
        $this->assertStringContainsString('$plugin->supported = [405, 503];', $version);
    }

    public function testUnknownMoodleBranchIsRejected(): void
    {
        $composer                          = $this->fixture();
        $composer['require']['moodle/lms'] = '>= 5.2 <= 5.3';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported Moodle version range');
        $this->generate($composer);
    }

    // Any constraint on a Moodle plugin is a minimum version, because that is all Moodle can express.
    public function testPluginRequirementsBecomeMinimumVersions(): void
    {
        $composer                                         = $this->fixture();
        $composer['require']['moodle-plugin/mod_example'] = '^20261123.9.2';
        $composer['require']['moodle-plugin/local_other'] = '*';

        $version = $this->generate($composer);

        $this->assertStringContainsString("'mod_example' =>  2026112309.02,", $version);
        $this->assertStringContainsString("'local_other' =>  ANY_VERSION\n", $version);
        $this->assertStringNotContainsString('symfony/yaml', $version);
    }

    public function testNoPluginRequirementsGivesEmptyDependencies(): void
    {
        $composer = $this->fixture();
        unset($composer['require']['moodle-plugin/mod_example']);

        $this->assertStringContainsString('$plugin->dependencies = [];', $this->generate($composer));
    }

    public function testCompoundPluginConstraintIsRejected(): void
    {
        $composer                                         = $this->fixture();
        $composer['require']['moodle-plugin/mod_example'] = '>=20261123.0 <20270101.0';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported version constraint');
        $this->generate($composer);
    }

    // Values end up in a doc comment, so they must not be able to end it.
    public function testCommentInjectionIsRejected(): void
    {
        $composer                       = $this->fixture();
        $composer['authors'][0]['name'] = 'Author */ echo "unsafe"; /*';

        $this->expectException(\InvalidArgumentException::class);
        $this->generate($composer);
    }
}
