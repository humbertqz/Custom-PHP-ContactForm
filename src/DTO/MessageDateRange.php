<?php

declare(strict_types=1);

namespace ContactModule\DTO;

final readonly class MessageDateRange
{
    private function __construct(
        public string $from,
        public string $to,
        public string $error,
    ) {
    }

    /** @param array<string,mixed> $query */
    public static function fromQuery(array $query): self
    {
        $from = self::date($query['from'] ?? '');
        $to = self::date($query['to'] ?? '');
        $error = match (true) {
            $from === null => 'Introduce una fecha de inicio válida.',
            $to === null => 'Introduce una fecha de fin válida.',
            $from !== '' && $to !== '' && $from > $to => 'La fecha de inicio debe ser anterior o igual a la de fin.',
            default => '',
        };

        return new self($from ?? '', $to ?? '', $error);
    }

    /** @return array<string,string> */
    public function parameters(): array
    {
        return array_filter(['from' => $this->from, 'to' => $this->to], static fn (string $date): bool => $date !== '');
    }

    private static function date(mixed $value): ?string
    {
        if ($value === '') {
            return '';
        }
        if (!is_string($value) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }
}
