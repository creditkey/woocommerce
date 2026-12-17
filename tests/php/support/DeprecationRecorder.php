<?php

declare(strict_types=1);

namespace CreditKeyTests;

final class DeprecationRecorder
{
    private array $events = [];
    private bool $active = false;

    public function start(): void
    {
        if ($this->active) {
            throw new \LogicException('Deprecation recording is already active.');
        }
        $this->events = [];
        set_error_handler(function (int $level, string $message, string $file): bool {
            $this->events[] = ['message' => $message, 'file' => $file];
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
        $this->active = true;
    }

    public function stop(): array
    {
        if ($this->active) {
            restore_error_handler();
            $this->active = false;
        }
        return $this->events;
    }
}
