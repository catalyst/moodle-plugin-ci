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

namespace MoodlePluginCI\Tests\Fake\Process;

use Symfony\Component\Process\Process;

/**
 * Passes the process that would be run to a callback, so a test can inspect it and fake what the command does.
 */
class CallbackExecute extends DummyExecute
{
    /** @var \Closure|null */
    public ?\Closure $onRun = null;

    public function passThroughProcess(Process $process): Process
    {
        if (null !== $this->onRun) {
            ($this->onRun)($process);
        }

        return parent::passThroughProcess($process);
    }
}
