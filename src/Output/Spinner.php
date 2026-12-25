<?php

/*
 * This file is part of the PHP-CLI package.
 *
 * (c) Jitendra Adhikari <jiten.adhikary@gmail.com>
 *     <https://github.com/adhocore>
 *
 * Licensed under MIT license.
 */

namespace Ahc\Cli\Output;

use Ahc\Cli\Exception\RuntimeException;
use InvalidArgumentException;
use Throwable;

use function array_map;
use function array_values;
use function base64_encode;
use function count;
use function fclose;
use function function_exists;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function register_shutdown_function;
use function stream_get_contents;
use function str_repeat;
use function strlen;

/**
 * The Spinner animates while a callable is running.
 *
 * @author Dimitri Sitchet Tomkeu <devcode.dst@gmail.com>
 */
class Spinner
{
    private const INTERVAL = 100000;

    private array $indicators = ['|', '/', '-', '\\'];

    private string $message = '';

    private Writer $writer;

    public function __construct(?Writer $writer = null)
    {
        $this->writer = $writer ?? new Writer();
    }

    /**
     * Set the message displayed beside the spinner.
     */
    public function message(string $message): self
    {
        $this->message = $message;

        return $this;
    }

    /**
     * Set the spinner frames.
     */
    public function indicators(array $indicators): self
    {
        if (count($indicators) < 2) {
            throw new InvalidArgumentException('The spinner must have at least two indicators.');
        }

        foreach ($indicators as $indicator) {
            if (!is_string($indicator) || $indicator === '') {
                throw new InvalidArgumentException('Spinner indicators must be non-empty strings.');
            }
        }

        $this->indicators = array_values($indicators);

        return $this;
    }

    /**
     * Run a task while the spinner animates.
     *
     * @throws Throwable The exception thrown by the task, if any.
     */
    public function run(callable $task): mixed
    {
        if (!function_exists('proc_open') || !function_exists('proc_terminate')) {
            throw new RuntimeException('The spinner requires the PHP proc_open and proc_terminate functions.');
        }

        $lineWidth = max(array_map('strlen', $this->indicators))
            + ($this->message === '' ? 0 : 1 + strlen($this->message));
        $config = base64_encode(json_encode([
            'indicators' => $this->indicators,
            'message'    => $this->message,
            'interval'   => self::INTERVAL,
            'lineWidth'  => $lineWidth,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        $worker = <<<'PHP'
$config = json_decode(base64_decode($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$index = 0;
while (true) {
    $frame = $config['indicators'][$index % count($config['indicators'])];
    $line = $frame . ($config['message'] === '' ? '' : ' ' . $config['message']);
    fwrite(STDOUT, "\r" . $line . str_repeat(' ', max(0, $config['lineWidth'] - strlen($line))));
    fflush(STDOUT);
    $index++;
    usleep($config['interval']);
}
PHP;

        $process = proc_open(
            [PHP_BINARY, '-r', $worker, $config],
            [
                0 => ['pipe', 'r'],
                1 => $this->writer->outputStream(),
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );

        if (!is_resource($process) || !isset($pipes[0], $pipes[2])) {
            throw new RuntimeException('Unable to start the spinner process.');
        }

        $stopped = false;
        $processToStop = $process;
        $writerToClear = $this->writer;
        $stop = static function () use (&$processToStop, &$writerToClear, $lineWidth, &$stopped): bool {
            if ($stopped) {
                return true;
            }

            $stopped = true;
            $terminated = is_resource($processToStop) && proc_terminate($processToStop, 9);
            if ($writerToClear instanceof Writer) {
                $writerToClear->raw("\r" . str_repeat(' ', $lineWidth) . "\r");
            }

            $processToStop = null;
            $writerToClear = null;

            return $terminated;
        };
        register_shutdown_function(static function () use ($stop): void {
            $stop();
        });

        fclose($pipes[0]);

        try {
            return $task();
        } finally {
            $terminated = $stop();
            $workerError = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            proc_close($process);

            if ($workerError !== '' || !$terminated) {
                throw new RuntimeException(trim($workerError) ?: 'Unable to stop the spinner process.');
            }
        }
    }
}
