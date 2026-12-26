<?php

declare(strict_types=1);

namespace Psalm\Tester\Process;

use Amp\DeferredCancellation;
use Psalm\Tester\Interrupted;
use Revolt\EventLoop;

use function Amp\delay;

/**
 * Turns the signals that would end this process into a cancellation, so that its child processes and files go first.
 */
final class Interrupts
{
    /**
     * @template T
     * @param DeferredCancellation $cancellation of every child process that $body starts
     * @param \Closure(): T $body returns or throws when its child processes have ended
     * @return T
     * @throws Interrupted on SIGINT, SIGTERM, SIGHUP and SIGQUIT, with ext-pcntl
     */
    public static function during(DeferredCancellation $cancellation, \Closure $body): mixed
    {
        $handlers = [];
        $callbacks = [];
        $interrupted = null;

        foreach (\function_exists('pcntl_signal') ? [\SIGINT, \SIGTERM, \SIGHUP, \SIGQUIT] : [] as $signal) {
            $handlers[$signal] = \pcntl_signal_get_handler($signal);
            $callbacks[] = EventLoop::unreference(EventLoop::onSignal($signal, static function (string $_, int $signal) use (&$interrupted, $cancellation): void {
                $interrupted ??= new Interrupted($signal);
                $cancellation->cancel();
            }));
        }

        try {
            // the event loop installs the handlers in its next turn, which has to come before the first child process
            delay(0);
            $result = $body();
            delay(0);
        } catch (\Throwable $e) {
            throw self::first($interrupted, $e);
        } finally {
            \array_map(EventLoop::cancel(...), $callbacks);

            foreach ($handlers as $signal => $handler) {
                \pcntl_signal($signal, \is_callable($handler) || \is_int($handler) ? $handler : \SIG_DFL);
            }
        }

        /** @var ?Interrupted $interrupted */
        return $interrupted === null ? $result : throw $interrupted;
    }

    private static function first(?Interrupted $interrupted, \Throwable $failure): \Throwable
    {
        return $interrupted ?? $failure;
    }
}
