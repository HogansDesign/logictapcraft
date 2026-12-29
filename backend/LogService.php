<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Backend;

use LogicTapcraft\Config\LogicTapcraftConfig;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Logging\LogSigns;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;
use Throwable;

/**
 * A file log: a PSR-3 logger to hand LogicTapcraft when your app has none of its own.
 * Each line leads with its level's road sign (LogicTapcraft\Logging\LogSigns), as the JS engine's DevLogger
 * lines do, then PSR-3's name for the level: "[2026-11-26 10:04:11] ⛔ ERROR: …".
 *
 * Starter code: use it as it is, or copy it and make it yours.
 */
class LogService implements LoggerInterface
{
    public string $logDir;
    public bool $useJsonFormat = false;
    /** The context key a line's detail goes under (DebugGate's): written only with debug on. */
    public const string DETAIL = DebugGate::DETAIL;

    /**
     * The config's debug: off, a DEBUG line is dropped and app_debug.log is never opened, and every other
     * line is written as DebugGate shows it (its detail key gone, each Throwable its class alone).
     */
    public bool $debug = false;

    /**
     * @param string $logDir
     * @param bool $useJsonFormat
     * @param bool $debug the LogicTapcraft config's debug (LogicTapcraftConfig::debugSetting())
     */
    public function __construct(string $logDir, bool $useJsonFormat = false, bool $debug = false)
    {
        $this->setLogDir($logDir);
        $this->setUseJsonFormat($useJsonFormat);
        $this->setDebug($debug);
    }

    /**
     * The log your logictapcraft.config.php names: its log.folder and its debug, read alone, so the log is there to say
     * what is wrong with the rest of the config.
     *
     * @param mixed $config what your config file returns
     * @throws RuntimeException when the config names no log
     * @throws \InvalidArgumentException naming what is wrong with log or debug
     */
    public static function fromConfig(mixed $config): self
    {
        $debug = LogicTapcraftConfig::debugSetting($config);
        $log = LogicTapcraftConfig::logSetting($config)
            ?? throw new RuntimeException("LogicTapcraft config names no log: add 'log' => ['folder' => …], or use a logger of your own");
        return new self($log['folder'], debug: $debug);
    }

    public function setDebug(bool $debug): void
    {
        $this->debug = $debug;
    }

    /**
     * @param string $logDir
     * @return void
     */
    public function setLogDir(string $logDir): void
    {
        // Made when the first line is written (write()), never here: building a logger touches no disk.
        $this->logDir = $logDir;
    }

    /**
     * @param bool $useJsonFormat
     * @return void
     */
    public function setUseJsonFormat(bool $useJsonFormat): void
    {
        $this->useJsonFormat = $useJsonFormat;
    }

    public function emergency(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::EMERGENCY, $message, $context);
    }

    public function alert(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::ALERT, $message, $context);
    }

    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::CRITICAL, $message, $context);
    }

    public function error(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::ERROR, $message, $context);
    }

    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::WARNING, $message, $context);
    }

    public function notice(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::NOTICE, $message, $context);
    }

    public function info(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::INFO, $message, $context);
    }

    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->log(LogLevel::DEBUG, $message, $context);
    }

    /**
     * PSR-3: one line per message, in the file for its level (app_error.log for emergency, alert,
     * critical and error; app_warn.log; app_info.log for notice and info; app_debug.log, only with debug
     * on: off, a DEBUG line is dropped before anything is written). {placeholders}
     * in the message are filled from the context; the context is appended as JSON, a Throwable in it
     * (PSR-3's "exception" key, or anywhere) written out as its class, message, code, file, line,
     * trace and cause, all on the one line.
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $level = (string) $level;
        $file = match ($level) {
            LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR => 'app_error.log',
            LogLevel::WARNING => 'app_warn.log',
            LogLevel::NOTICE, LogLevel::INFO => 'app_info.log',
            LogLevel::DEBUG => 'app_debug.log',
            default => throw new InvalidArgumentException("Unknown log level: $level"),
        };
        if (!$this->debug) {
            if ($level === LogLevel::DEBUG) {
                return;
            }
            $context = DebugGate::plain($context);
        }
        $text = (string) $message;
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof Stringable) {
                $text = str_replace('{' . $key . '}', (string) $value, $text);
            }
        }
        if ($context !== []) {
            $text .= ' ' . json_encode(self::writable($context), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        $this->write($file, $text, $level);
    }

    /**
     * The context with every Throwable in it turned into what can be written (json_encode makes one {}).
     *
     * @param array<mixed> $context
     * @return array<mixed>
     */
    private static function writable(array $context): array
    {
        foreach ($context as $key => $value) {
            if ($value instanceof Throwable) {
                $context[$key] = self::throwable($value);
            } elseif (is_array($value)) {
                $context[$key] = self::writable($value);
            } elseif ($value instanceof \stdClass) {
                $context[$key] = (object) self::writable(get_object_vars($value));
            }
        }
        return $context;
    }

    /** @return array<string, mixed> */
    private static function throwable(Throwable $e): array
    {
        return [
            'class' => $e::class,
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ] + ($e->getPrevious() !== null ? ['previous' => self::throwable($e->getPrevious())] : []);
    }

    /** An exception nothing caught: one fixed line, the exception whole in its context (its text and trace only with debug on). */
    public function exception(Throwable $e): void
    {
        $this->critical('An exception was not caught; the request failed.', ['exception' => $e]);
    }

    /**
     * @param string $filename
     * @param string $message
     * @param string $level a PSR-3 level
     * @return void
     */
    private function write(string $filename, string $message, string $level): void
    {
        // Made again whenever it is gone. Another request may make it first, so a failure is not one.
        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0775, true);
        }

        $sign = LogSigns::sign($level);
        $level = strtoupper($level);

        if ($this->useJsonFormat) {
            $timestamp = date('Y-m-d\TH:i:sP');
            $logLine = json_encode([
                'timestamp' => $timestamp,
                'level' => $level,
                'sign' => $sign,
                'message' => $message,
                'file' => $filename,
                'host' => gethostname()
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } else {
            $timestamp = date('Y-m-d H:i:s');
            // One entry, one line: a line break in the message (or a value filled into it) is written as
            // \r or \n, so no text logged can start a line of its own that reads as another entry.
            $logLine = "[$timestamp] $sign $level: " . strtr($message, ["\r" => '\\r', "\n" => '\\n']);
        }

        file_put_contents(
            "$this->logDir/$filename",
            $logLine . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }
}
