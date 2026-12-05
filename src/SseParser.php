<?php

declare(strict_types=1);

namespace ShoofAI;

/**
 * Turns chunks of a server-sent event stream into (event, data) calls.
 *
 * @internal
 */
final class SseParser
{
    private string $buffer = '';
    private string $event = 'message';
    /** @var list<string> */
    private array $data = [];

    /** @param callable(string, string): void $onEvent */
    public function __construct(private $onEvent)
    {
    }

    public function push(string $chunk): void
    {
        $this->buffer .= $chunk;
        while (($i = strpos($this->buffer, "\n")) !== false) {
            $line = rtrim(substr($this->buffer, 0, $i), "\r");
            $this->buffer = substr($this->buffer, $i + 1);
            $this->line($line);
        }
    }

    public function end(): void
    {
        if ($this->buffer !== '') {
            $this->line(rtrim($this->buffer, "\r"));
            $this->buffer = '';
        }
        $this->line('');
    }

    private function line(string $line): void
    {
        if ($line === '') {
            if ($this->data) {
                ($this->onEvent)($this->event, implode("\n", $this->data));
            }
            $this->event = 'message';
            $this->data = [];
            return;
        }
        if ($line[0] === ':') {
            return;
        }
        [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
        if (str_starts_with($value, ' ')) {
            $value = substr($value, 1);
        }
        if ($field === 'event') {
            $this->event = $value;
        } elseif ($field === 'data') {
            $this->data[] = $value;
        }
    }
}
