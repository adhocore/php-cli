<?php

/*
 * This file is part of the PHP-CLI package.
 *
 * (c) Jitendra Adhikari <jiten.adhikary@gmail.com>
 *     <https://github.com/adhocore>
 *
 * Licensed under MIT license.
 */

namespace Ahc\Cli\Input;

use Ahc\Cli\Helper\Terminal;

use function array_filter;
use function constant;
use function defined;
use function fgets;
use function fopen;
use function implode;
use function is_array;
use function is_object;
use function rtrim;
use function shell_exec;
use function stream_get_contents;
use function stream_select;

use const DIRECTORY_SEPARATOR;
use const PHP_EOL;
use const STDIN;

/**
 * Cli Reader.
 *
 * @author  Jitendra Adhikari <jiten.adhikary@gmail.com>
 * @license MIT
 *
 * @link    https://github.com/adhocore/cli
 */
class Reader
{
    /** @var resource Input file handle */
    protected $stream;

    /**
     * Constructor.
     *
     * @param string|null $path Read path. Defaults to STDIN.
     */
    public function __construct(?string $path = null)
    {
        $this->stream = $path ? fopen($path, 'r') : STDIN;
    }

    /**
     * Read a line from configured stream (or terminal).
     *
     * @param mixed         $default The default value.
     * @param callable|null $fn      The validator/sanitizer callback.
     *
     * @return mixed
     */
    public function read($default = null, ?callable $fn = null): mixed
    {
        $in = rtrim(fgets($this->stream), "\r\n");

        if ('' === $in && null !== $default) {
            return $default;
        }

        return $fn ? $fn($in) : $in;
    }

    /**
     * Same like read but it reads all the lines.
     *
     * @codeCoverageIgnore
     *
     * @param callable|null $fn The validator/sanitizer callback.
     *
     * @return string
     */
    public function readAll(?callable $fn = null): string
    {
        $in = stream_get_contents($this->stream);

        return $fn ? $fn($in) : $in;
    }

    /**
     * Read content piped to the stream without waiting.
     *
     * @codeCoverageIgnore
     *
     * @param callable|null $fn The callback to execute if stream is empty.
     *
     * @return string
     */
    public function readPiped(?callable $fn = null): string
    {
        $stdin = '';
        $read  = [$this->stream];
        $write = [];
        $exept = [];

        if (stream_select($read, $write, $exept, 0) === 1) {
            while ($line = fgets($this->stream)) {
                $stdin .= $line;
            }
        }

        if ('' === $stdin) {
            return $fn ? $fn($this) : '';
        }

        return $stdin;
    }

    /**
     * Read a line from configured stream (or terminal) but don't echo it back.
     *
     * @param callable|null $fn The validator/sanitizer callback.
     *
     * @return mixed
     */
    public function readHidden($default = null, ?callable $fn = null): mixed
    {
        if ('\\' === DIRECTORY_SEPARATOR) {
            if (!Terminal::canExecuteFunction('shell_exec')) {
                return $this->read($default, $fn);
            }

            return $this->readHiddenWinOS($default, $fn);
        }

        $isTest = defined('RUNNING_TEST');
        $restore = null;

        if (!$isTest && Terminal::canExecuteFunction('shell_exec')) {
            shell_exec('stty -echo');
            $restore = fn() => shell_exec('stty echo');
        } elseif (!$isTest && $this->canUsePosix()) {
            $orig = posix_tty_getattr($this->stream);
            if (is_array($orig)) {
                $orig = (object) $orig;
            }

            if (is_object($orig) && isset($orig->c_lflag)) {
                $echo = constant('ECHO')
                    | (defined('ECHOK') ? constant('ECHOK') : 0)
                    | (defined('ECHOCTL') ? constant('ECHOCTL') : 0);

                $mod = clone $orig;
                $mod->c_lflag &= ~$echo;
                posix_tty_setattr($this->stream, constant('TCSANOW'), $mod);
                $restore = fn() => posix_tty_setattr($this->stream, constant('TCSANOW'), $orig);
            }
        }

        try {
            $in = $this->read($default, $fn);
        } finally {
            if ($restore) {
                $restore();
            }

            echo PHP_EOL;
        }

        return $in;
    }

    /**
     * Read a line from configured stream (or terminal) but don't echo it back.
     *
     * @codeCoverageIgnore
     *
     * @param callable|null $fn The validator/sanitizer callback.
     *
     * @return mixed
     */
    protected function readHiddenWinOS($default = null, ?callable $fn = null): mixed
    {
        $cmd = 'powershell -Command ' . implode('; ', array_filter([
            '$pword = Read-Host -AsSecureString',
            '$pword = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($pword)',
            '$pword = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($pword)',
            'echo $pword',
        ]));

        $in = rtrim(shell_exec($cmd), "\r\n");

        if ('' === $in && null !== $default) {
            return $default;
        }

        return $fn ? $fn($in) : $in;
    }

    /**
     * Check if we can use posix functions to read hidden input
     */
    private function canUsePosix(): bool
    {
        return function_exists('posix_isatty')
            && posix_isatty($this->stream)
            && function_exists('posix_tty_getattr')
            && function_exists('posix_tty_setattr')
            && defined('ECHO')
            && defined('TCSANOW');
    }
}
