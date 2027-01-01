<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Console\Run;

/**
 * Cross-platform optional Unix `ext-pcntl` helper providing guarded signal
 * masking (`pcntl_sigprocmask`), child process reaping (`pcntl_waitid`), and
 * Darwin QoS inspection (`pcntl_getqos_class`), degrading cleanly to no-ops on
 * Windows and hosts without `ext-pcntl`.
 *
 * Avoids Linux-only functions (`pcntl_getcpu`, `pcntl_getcpuaffinity`,
 * `pcntl_setns`) so behavior stays portable across Windows, macOS, and Linux.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class UnixProcessControl
{
    public function isSignalMaskSupported(): bool
    {
        return PHP_OS_FAMILY !== 'Windows'
            && function_exists('pcntl_sigprocmask')
            && defined('SIG_BLOCK')
            && defined('SIG_SETMASK');
    }

    public function isChildWaitSupported(): bool
    {
        return PHP_OS_FAMILY !== 'Windows'
            && function_exists('pcntl_waitid')
            && defined('P_PID')
            && defined('WEXITED');
    }

    public function isQosSupported(): bool
    {
        return PHP_OS_FAMILY !== 'Windows' && function_exists('pcntl_getqos_class');
    }

    /**
     * Executes `$callback` with termination signals temporarily masked on Unix
     * hosts where `pcntl_sigprocmask()` is available, falling back directly on
     * Windows or when `ext-pcntl` is absent.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withMaskedSignals(callable $callback): mixed
    {
        $signals = self::terminationSignals();
        $sigBlock = self::intConstant('SIG_BLOCK');
        $sigSetmask = self::intConstant('SIG_SETMASK');

        if (!$this->isSignalMaskSupported() || $signals === [] || $sigBlock === null || $sigSetmask === null) {
            return $callback();
        }

        $previous = [];
        if (function_exists('pcntl_sigprocmask')) {
            @pcntl_sigprocmask($sigBlock, $signals, $previous);
        }

        try {
            return $callback();
        } finally {
            if (function_exists('pcntl_sigprocmask') && is_array($previous)) {
                @pcntl_sigprocmask($sigSetmask, $previous);
            }
        }
    }

    /**
     * Waits for a child process via `pcntl_waitid()`, returning exit metadata
     * or `null` on Windows, unsupported hosts, invalid PIDs, or non-blocking
     * calls where the child has not exited yet.
     *
     * @return array{pid: int, status: int, code: int, signo: int}|null
     */
    public function waitForChild(int $pid, bool $blocking = true): ?array
    {
        if ($pid <= 0 || !$this->isChildWaitSupported() || !function_exists('pcntl_waitid')) {
            return null;
        }

        $idType = self::intConstant('P_PID');
        $flags = self::resolveWaitFlags($blocking);
        if ($idType === null || $flags === null) {
            return null;
        }

        $info = [];
        if (!@pcntl_waitid($idType, $pid, $info, $flags) || !is_array($info) || $info === []) {
            return null;
        }

        return [
            'pid' => self::intField($info, 'pid'),
            'status' => self::intField($info, 'status'),
            'code' => self::intField($info, 'code'),
            'signo' => self::intField($info, 'signo'),
        ];
    }

    public function currentQosClass(): ?string
    {
        if (!$this->isQosSupported() || !function_exists('pcntl_getqos_class')) {
            return null;
        }

        $qos = @pcntl_getqos_class();

        return strtolower($qos->name);
    }

    /**
     * @return array{os: string, signalMask: bool, childWait: bool, qosClass: ?string}
     */
    public function diagnostics(): array
    {
        return [
            'os' => PHP_OS_FAMILY,
            'signalMask' => $this->isSignalMaskSupported(),
            'childWait' => $this->isChildWaitSupported(),
            'qosClass' => $this->currentQosClass(),
        ];
    }

    private static function resolveWaitFlags(bool $blocking): ?int
    {
        $wexited = self::intConstant('WEXITED');
        if ($wexited === null) {
            return null;
        }

        $wnohang = !$blocking ? self::intConstant('WNOHANG') : null;

        return $wnohang !== null ? ($wexited | $wnohang) : $wexited;
    }

    /**
     * @return list<int>
     */
    private static function terminationSignals(): array
    {
        $signals = [];
        foreach (['SIGTERM', 'SIGINT', 'SIGHUP'] as $name) {
            $value = self::intConstant($name);
            if ($value !== null) {
                $signals[] = $value;
            }
        }

        return $signals;
    }

    private static function intConstant(string $name): ?int
    {
        if (!defined($name)) {
            return null;
        }

        $value = constant($name);

        return is_int($value) ? $value : null;
    }

    /**
     * @param  array<mixed>  $info
     */
    private static function intField(array $info, string $key): int
    {
        $value = $info[$key] ?? 0;

        return is_int($value) ? $value : 0;
    }
}
