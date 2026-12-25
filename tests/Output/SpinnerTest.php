<?php

/*
 * This file is part of the PHP-CLI package.
 *
 * (c) Jitendra Adhikari <jiten.adhikary@gmail.com>
 *     <https://github.com/adhocore>
 *
 * Licensed under MIT license.
 */

namespace Ahc\Cli\Test\Output;

use Ahc\Cli\Output\Spinner;
use Ahc\Cli\Output\Writer;
use Ahc\Cli\Test\CliTestCase;
use InvalidArgumentException;
use LogicException;

class SpinnerTest extends CliTestCase
{
    public function test_run_animates_and_returns_task_result()
    {
        $spinner = new Spinner(new Writer(static::$ou));

        $result = $spinner
            ->message('Loading')
            ->indicators(['-', '\\', '|', '/'])
            ->run(static function () {
                usleep(300000);

                return 'done';
            });

        $this->assertSame('done', $result);
        $this->assertStringContainsString('Loading', file_get_contents(static::$ou));
    }

    public function test_run_rethrows_task_exception()
    {
        $spinner = new Spinner(new Writer(static::$ou));

        $this->expectException(LogicException::class);

        $spinner->run(static function () {
            usleep(150000);

            throw new LogicException('Task failed');
        });
    }

    public function test_run_handles_a_task_that_finishes_immediately()
    {
        $spinner = new Spinner(new Writer(static::$ou));

        $this->assertSame('done', $spinner->run(static function () {
            return 'done';
        }));
    }

    public function test_indicators_require_at_least_two_non_empty_strings()
    {
        $spinner = new Spinner(new Writer(static::$ou));

        $this->expectException(InvalidArgumentException::class);

        $spinner->indicators(['']);
    }
}
