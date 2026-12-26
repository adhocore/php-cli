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
        $spinner = $this->interactiveSpinner();

        $result = $spinner
            ->message('Loading', 'green')
            ->indicators(['-', '\\', '|', '/'])
            ->interval(50)
            ->run(static function () {
                usleep(300000);

                return 'done';
            });

        $this->assertSame('done', $result);
        $output = preg_replace('/\033\[[0-9;]*m/', '', file_get_contents(static::$ou));
        $this->assertStringContainsString('- Loading' . "\r", $output);
    }

    public function test_run_rethrows_task_exception()
    {
        $spinner = $this->interactiveSpinner();

        $this->expectException(LogicException::class);

        $spinner->run(static function () {
            usleep(150000);

            throw new LogicException('Task failed');
        });
    }

    public function test_run_handles_a_task_that_finishes_immediately()
    {
        $spinner = $this->interactiveSpinner();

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

    public function test_run_does_not_animate_when_output_is_not_interactive()
    {
        $spinner = new Spinner(new Writer(static::$ou));

        $this->assertSame('done', $spinner->message('Loading')->run(static function () {
            return 'done';
        }));
        $this->assertSame('', file_get_contents(static::$ou));
    }

    public function test_interval_must_be_within_supported_range()
    {
        $spinner = new Spinner(new Writer(static::$ou));

        $this->expectException(InvalidArgumentException::class);

        $spinner->interval(0);
    }

    private function interactiveSpinner(): Spinner
    {
        return new class(new Writer(static::$ou)) extends Spinner {
            protected function isOutputInteractive(): bool
            {
                return true;
            }
        };
    }
}
