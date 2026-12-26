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
use Ahc\Cli\Helper\InflectsString;
use InvalidArgumentException;
use Throwable;

use function array_map;
use function array_values;
use function base64_encode;
use function count;
use function defined;
use function error_log;
use function fflush;
use function fclose;
use function fgets;
use function function_exists;
use function getmypid;
use function is_resource;
use function is_string;
use function json_encode;
use function max;
use function microtime;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_kill;
use function pcntl_signal;
use function pcntl_waitpid;
use function pcntl_wifexited;
use function pcntl_wifsignaled;
use function pcntl_wexitstatus;
use function pcntl_wtermsig;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function register_shutdown_function;
use function stream_get_contents;
use function stream_isatty;
use function stream_set_timeout;
use function str_repeat;
use function usleep;

/**
 * The Spinner animates while a callable is running.
 *
 * @author Dimitri Sitchet Tomkeu <devcode.dst@gmail.com>
 */
class Spinner
{
    use InflectsString;

    private const DEFAULT_INTERVAL_MS = 100;

    private const MIN_INTERVAL_MS = 1;

    private const MAX_INTERVAL_MS = 1000;

    private const WORKER_READY_TIMEOUT_SECONDS = 5;

    private const PROCESS_STOP_TIMEOUT_MS = 2000;

    private const CHILD_STOP_TIMEOUT_MS = 2000;

    /** @var string[] */
    private array $indicators = ['|', '/', '-', '\\'];

    private int $interval = self::DEFAULT_INTERVAL_MS * 1000;

    private string $message = '';

    private ?string $messageStyle = null;

    private Writer $writer;

    /**
     * Create a spinner using the provided writer or the default writer.
     *
     * @param Writer|null $writer Writer used to render the spinner.
     */
    public function __construct(?Writer $writer = null)
    {
        $this->writer = $writer ?? new Writer();
    }

    /**
     * Set the message displayed beside the spinner.
     *
     * @param string      $message Message displayed beside each frame.
     * @param string|null $style   Optional colorizer style applied to the message.
     *
     * @return self
     *
     * @throws InvalidArgumentException If the style is an empty string.
     */
    public function message(string $message, ?string $style = null): self
    {
        if ($style === '') {
            throw new InvalidArgumentException('The message style must not be empty.');
        }

        $this->message      = $message;
        $this->messageStyle = $style;

        return $this;
    }

    /**
     * Set the spinner frames.
     *
     * @param string[] $indicators At least two non-empty frame strings.
     *
     * @return self
     *
     * @throws InvalidArgumentException If fewer than two valid indicators are provided.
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
     * Set the delay between spinner frames in milliseconds.
     *
     * @param int $milliseconds Delay from 1 to 1000 milliseconds.
     *
     * @return self
     *
     * @throws InvalidArgumentException If the delay is outside the supported range.
     */
    public function interval(int $milliseconds): self
    {
        if ($milliseconds < self::MIN_INTERVAL_MS || $milliseconds > self::MAX_INTERVAL_MS) {
            throw new InvalidArgumentException(
                'The spinner interval must be between ' . self::MIN_INTERVAL_MS . ' and ' . self::MAX_INTERVAL_MS . ' milliseconds.'
            );
        }

        $this->interval = $milliseconds * 1000;

        return $this;
    }

    /**
     * Run a task while the spinner animates.
     *
     * @param callable $task Task to run while the spinner is displayed.
     *
     * @return mixed The value returned by the task.
     *
     * @throws Throwable The exception thrown by the task, if any.
     */
    public function run(callable $task): mixed
    {
        if (!$this->isOutputInteractive()) {
            return $task();
        }

        $message   = $this->formattedMessage();
        $lineWidth = $this->computeLineWidth($this->message);

        if ($this->supportsForking()) {
            return $this->runWithFork($task, $message, $lineWidth);
        }

        return $this->runWithProcess($task, $message, $lineWidth);
    }

    /**
     * Calculate the visible width needed to clear a complete spinner line.
     *
     * @param string $rawMessage Unformatted message, without ANSI sequences.
     *
     * @return int Visible width of the widest spinner frame and message.
     */
    private function computeLineWidth(string $rawMessage): int
    {
        $indicatorWidth = max(array_map([$this, 'strwidth'], $this->indicators));
        $messageWidth   = $rawMessage === '' ? 0 : 1 + $this->strwidth($rawMessage);

        return $indicatorWidth + $messageWidth;
    }

    /**
     * Determine whether the writer targets an interactive terminal.
     *
     * @return bool Whether spinner animation can be written without polluting redirected output.
     */
    protected function isOutputInteractive(): bool
    {
        $stream = $this->writer->outputStream();

        return function_exists('stream_isatty') && is_resource($stream) && stream_isatty($stream);
    }

    /**
     * Check whether the required PCNTL functions and signals are available.
     *
     * @return bool Whether the fork-based animation strategy is supported.
     */
    private function supportsForking(): bool
    {
        foreach ([
            'pcntl_async_signals',
            'pcntl_fork',
            'pcntl_kill',
            'pcntl_signal',
            'pcntl_waitpid',
            'pcntl_wifexited',
            'pcntl_wifsignaled',
            'pcntl_wexitstatus',
            'pcntl_wtermsig',
        ] as $function) {
            if (!function_exists($function)) {
                return false;
            }
        }

        return defined('SIGINT')
            && defined('SIGKILL')
            && defined('SIGTERM')
            && defined('SIG_DFL')
            && defined('WNOHANG');
    }

    /**
     * Apply the configured colorizer style to the message.
     *
     * @return string Message formatted for display.
     */
    private function formattedMessage(): string
    {
        if ($this->messageStyle === null || $this->message === '') {
            return $this->message;
        }

        return $this->writer->colorizer()->{$this->messageStyle}($this->message);
    }

    /**
     * Animate frames in the forked child until it receives a stop signal.
     *
     * @param string $message   Formatted message displayed beside each frame.
     * @param int    $lineWidth Visible width of the line to clear on exit.
     *
     * @return void
     */
    private function animateInChild(string $message, int $lineWidth): void
    {
        $running = true;
        pcntl_async_signals(true);

        $stop = static function () use (&$running): void {
            $running = false;
        };

        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGTERM, $stop);

        $index = 0;
        while ($running) {
            $this->writer->raw($this->frame($index++, $message, $lineWidth));
            $this->flushOutput();
            usleep($this->interval);
        }

        $this->clearLine($lineWidth);
        $this->flushOutput();

        $pid = getmypid();
        if ($pid !== false) {
            pcntl_signal(SIGTERM, SIG_DFL);
            if (pcntl_kill($pid, SIGTERM)) {
                exit(0);
            }
        }

        exit(1);
    }

    /**
     * Run the task while a forked child animates the spinner.
     *
     * @param callable $task      Task to run while the spinner is displayed.
     * @param string   $message   Formatted message displayed beside each frame.
     * @param int      $lineWidth Visible width of the spinner line.
     *
     * @return mixed The value returned by the task.
     *
     * @throws RuntimeException If the child cannot be started or cleaned up.
     * @throws Throwable        The exception thrown by the task, if any.
     */
    private function runWithFork(callable $task, string $message, int $lineWidth): mixed
    {
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('Unable to fork the spinner process.');
        }

        if ($pid === 0) {
            $this->animateInChild($message, $lineWidth);
        }

        $processToStop = $pid;
        $stop = function () use (&$processToStop, $lineWidth): ?string {
            if ($processToStop === null) {
                return null;
            }

            $reaped = false;
            $error  = $this->stopForkedChild($processToStop, $lineWidth, $reaped);
            if ($reaped) {
                $processToStop = null;
            }

            return $error;
        };

        register_shutdown_function(static function () use ($stop): void {
            $error = $stop();
            if ($error !== null) {
                error_log('Spinner cleanup failed: ' . $error);
            }
        });

        return $this->runWithCleanup($task, $stop);
    }

    /**
     * Stop and reap the forked child, escalating if graceful shutdown times out.
     *
     * @param int   $pid      Process ID of the spinner child.
     * @param int   $lineWidth Visible width of the spinner line.
     * @param bool  $reaped   Set to true when the child has been reaped.
     *
     * @return string|null Cleanup error message, or null on success.
     */
    private function stopForkedChild(int $pid, int $lineWidth, bool &$reaped): ?string
    {
        pcntl_kill($pid, SIGTERM);

        $status = 0;
        $waited = $this->waitForChild($pid, $status, self::CHILD_STOP_TIMEOUT_MS);
        $forced = false;

        if ($waited === 0) {
            $forced = pcntl_kill($pid, SIGKILL);
            $waited = pcntl_waitpid($pid, $status);
            if ($waited === $pid) {
                $reaped = true;
            }
        } elseif ($waited === 1) {
            $reaped = true;
        }

        if (!$reaped) {
            return $waited === -1
                ? 'Unable to reap the spinner process.'
                : 'The spinner process did not exit after termination.';
        }

        $this->clearLine($lineWidth);

        if (pcntl_wifexited($status)) {
            return pcntl_wexitstatus($status) === 0
                ? null
                : 'The spinner process exited unexpectedly.';
        }

        if (pcntl_wifsignaled($status)) {
            $signal = pcntl_wtermsig($status);
            if ($signal === SIGTERM || ($forced && $signal === SIGKILL)) {
                return null;
            }
        }

        return 'The spinner process exited unexpectedly.';
    }

    /**
     * Wait for a forked child without blocking beyond the specified timeout.
     *
     * @param int $pid       Process ID of the child to wait for.
     * @param int $status    Receives the child process status.
     * @param int $timeoutMs Maximum wait time in milliseconds.
     *
     * @return int 1 if reaped, 0 on timeout, or -1 on error.
     */
    private function waitForChild(int $pid, int &$status, int $timeoutMs): int
    {
        $deadline = microtime(true) + ($timeoutMs / 1000);

        while (microtime(true) < $deadline) {
            $result = pcntl_waitpid($pid, $status, WNOHANG);
            if ($result === $pid) {
                return 1;
            }
            if ($result === -1) {
                return -1;
            }

            usleep(10_000);
        }

        $result = pcntl_waitpid($pid, $status, WNOHANG);
        if ($result === $pid) {
            return 1;
        }
        if ($result === -1) {
            return -1;
        }

        return 0;
    }

    /**
     * Run the task while a PHP subprocess animates the spinner.
     *
     * @param callable $task      Task to run while the spinner is displayed.
     * @param string   $message   Formatted message displayed beside each frame.
     * @param int      $lineWidth Visible width of the spinner line.
     *
     * @return mixed The value returned by the task.
     *
     * @throws RuntimeException If the worker cannot be started or stopped.
     * @throws Throwable        The exception thrown by the task, if any.
     */
    private function runWithProcess(callable $task, string $message, int $lineWidth): mixed
    {
        if (!function_exists('proc_open') || !function_exists('proc_terminate')) {
            throw new RuntimeException('The spinner requires the PHP proc_open and proc_terminate functions.');
        }

        if (!is_string(PHP_BINARY) || PHP_BINARY === '') {
            throw new RuntimeException('The spinner cannot determine the PHP executable.');
        }

        $config = base64_encode(json_encode([
            'indicators'      => $this->indicators,
            'indicatorWidths' => array_map([$this, 'strwidth'], $this->indicators),
            'message'         => $message,
            'hasMessage'      => $this->message !== '',
            'messageWidth'    => $this->strwidth($this->message),
            'interval'        => $this->interval,
            'lineWidth'       => $lineWidth,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        $worker = <<<'PHP'
$config = json_decode(base64_decode($argv[1]), true, 512, JSON_THROW_ON_ERROR);
fwrite(STDERR, "READY\n");
fflush(STDERR);
$index = 0;
while (true) {
    $frameIndex = $index % count($config['indicators']);
    $frame = $config['indicators'][$frameIndex];
    $line = $frame . ($config['hasMessage'] ? ' ' . $config['message'] : '');
    $frameWidth = $config['indicatorWidths'][$frameIndex]
        + ($config['hasMessage'] ? 1 + $config['messageWidth'] : 0);
    fwrite(STDOUT, "\r" . $line . str_repeat(' ', max(0, $config['lineWidth'] - $frameWidth)));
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

        fclose($pipes[0]);

        stream_set_timeout($pipes[2], self::WORKER_READY_TIMEOUT_SECONDS);
        $ready = fgets($pipes[2]);

        $processToStop = $process;
        $stderrToRead  = $pipes[2];
        $workerError   = '';
        $stop = function () use (&$processToStop, &$stderrToRead, &$workerError, $lineWidth): ?string {
            if (!is_resource($processToStop)) {
                return null;
            }

            $status          = proc_get_status($processToStop);
            $unexpectedExit  = !$status['running'];

            if (!$unexpectedExit) {
                proc_terminate($processToStop);

                if (!$this->waitForProcess($processToStop, self::PROCESS_STOP_TIMEOUT_MS)) {
                    proc_terminate($processToStop);
                    if (!$this->waitForProcess($processToStop, self::PROCESS_STOP_TIMEOUT_MS)) {
                        return 'The spinner process did not exit after termination.';
                    }
                }
            }

            $this->writer->raw("\r" . str_repeat(' ', $lineWidth) . "\r");

            $workerError = is_resource($stderrToRead) ? stream_get_contents($stderrToRead) : '';
            if (is_resource($stderrToRead)) {
                fclose($stderrToRead);
            }

            proc_close($processToStop);
            $processToStop = null;
            $stderrToRead  = null;

            if ($workerError !== '') {
                error_log(trim($workerError));
            }

            return $unexpectedExit ? 'The spinner process exited unexpectedly.' : null;
        };

        register_shutdown_function(static function () use ($stop): void {
            $error = $stop();
            if ($error !== null) {
                error_log('Spinner cleanup failed: ' . $error);
            }
        });

        if ($ready !== "READY\n") {
            $stopError  = $stop();
            $workerError = ($ready === false ? '' : $ready) . $workerError;
            $message = 'Unable to initialize the spinner process: ' . trim($workerError);
            if ($stopError !== null) {
                $message .= ' (' . $stopError . ')';
            }

            throw new RuntimeException($message);
        }

        return $this->runWithCleanup($task, $stop);
    }

    /**
     * Poll a subprocess until it exits or the timeout expires.
     *
     * @param resource $process  Process resource returned by proc_open().
     * @param int      $timeoutMs Maximum wait time in milliseconds.
     *
     * @return bool Whether the process has exited.
     */
    private function waitForProcess($process, int $timeoutMs): bool
    {
        $deadline = microtime(true) + ($timeoutMs / 1000);

        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                return true;
            }

            usleep(10_000);
        } while (microtime(true) < $deadline);

        return !proc_get_status($process)['running'];
    }

    /**
     * Run a task and cleanup while preserving the task's original exception.
     *
     * @param callable $task    Task to run.
     * @param callable $cleanup Cleanup callback returning null or an error message.
     *
     * @return mixed The value returned by the task.
     *
     * @throws Throwable The exception thrown by the task, if any.
     */
    private function runWithCleanup(callable $task, callable $cleanup): mixed
    {
        $taskError = null;
        $result    = null;

        try {
            $result = $task();
        } catch (Throwable $error) {
            $taskError = $error;
        }

        try {
            $cleanupError = $cleanup();
        } catch (Throwable $error) {
            $cleanupError = $error->getMessage();
        }

        if ($taskError !== null) {
            if ($cleanupError !== null) {
                error_log('Spinner cleanup failed: ' . $cleanupError);
            }

            throw $taskError;
        }

        if ($cleanupError !== null) {
            throw new RuntimeException($cleanupError);
        }

        return $result;
    }

    /**
     * Render one spinner frame with padding to erase remnants of wider frames.
     *
     * @param int    $index     Index of the frame to render.
     * @param string $message   Formatted message displayed beside the frame.
     * @param int    $lineWidth Visible width of the widest spinner line.
     *
     * @return string Rendered frame with carriage return and trailing padding.
     */
    private function frame(int $index, string $message, int $lineWidth): string
    {
        $indicator = $this->indicators[$index % count($this->indicators)];
        $line      = $indicator . ($message === '' ? '' : ' ' . $message);
        $width     = $this->strwidth($indicator) + ($this->message === '' ? 0 : 1 + $this->strwidth($this->message));

        return "\r" . $line . str_repeat(' ', max(0, $lineWidth - $width));
    }

    /**
     * Erase the current spinner line from the output.
     *
     * @param int $lineWidth Visible width of the line to clear.
     *
     * @return void
     */
    private function clearLine(int $lineWidth): void
    {
        $this->writer->raw("\r" . str_repeat(' ', $lineWidth) . "\r");
    }

    /**
     * Flush the writer's output stream when it is a valid resource.
     *
     * @return void
     */
    private function flushOutput(): void
    {
        $stream = $this->writer->outputStream();
        if (is_resource($stream)) {
            fflush($stream);
        }
    }
}
