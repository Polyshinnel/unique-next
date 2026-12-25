<?php

namespace App\Domain\Feed\Services;

use Carbon\CarbonInterface;
use DateTimeInterface;

final class FeedValue
{
    public function __construct(private readonly FeedSources $sources) {}

    public function resolve(array $binding, array $context, array $tables, CarbonInterface $date): ?string
    {
        $source = $binding['source'] ?? null;
        if ($source === null) {
            return null;
        }

        $value = $source === 'constant'
            ? ($binding['constant'] ?? '')
            : $this->sources->value($source, $context, $date);

        $map = $tables[$binding['map'] ?? ''] ?? null;
        $missing = $value === null || ($value === '' && $source !== 'constant');
        if ($missing) {
            $value = $this->substitute($binding['missing'] ?? 'omit', $binding['default'] ?? '', $value, 'Значение отсутствует.');
        } elseif ($map !== null) {
            $key = $this->text($value);
            $value = array_key_exists($key, $map['values'])
                ? $map['values'][$key]
                : $this->substitute($map['unmatched'] ?? 'keep', $map['default'] ?? '', $value, 'Нет соответствия в таблице «'.$map['key'].'».');
        }

        if ($value !== null && $value !== '') {
            $value = match ($binding['format'] ?? 'text') {
                'number' => $this->number($value, $binding),
                'date' => $this->date($value, $binding),
                'boolean' => $this->boolean($value, $binding),
                default => $this->text($value),
            };

            if (($binding['html'] ?? 'keep') === 'strip') {
                $value = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($value, 'UTF-8'));
            if (filled($binding['max_length'] ?? null)) {
                $value = mb_substr($value, 0, (int) $binding['max_length']);
            }
        }

        if (($binding['required'] ?? false) && ($value === null || trim($value) === '')) {
            throw new FeedRenderException('Обязательное значение отсутствует.');
        }

        return $value;
    }

    private function substitute(string $behavior, string $default, mixed $value, string $message): mixed
    {
        return match ($behavior) {
            'keep' => $value,
            'empty' => '',
            'default' => $default,
            'error' => throw new FeedRenderException($message),
            default => null,
        };
    }

    private function text(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    private function number(mixed $value, array $binding): string
    {
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            throw new FeedRenderException('Значение невозможно записать как число.');
        }

        return number_format((float) $value, (int) ($binding['decimals'] ?? 2), ($binding['decimal_separator'] ?? '.') === 'comma' ? ',' : '.', '');
    }

    private function date(mixed $value, array $binding): string
    {
        if (! $value instanceof DateTimeInterface) {
            $date = date_parse((string) $value);
            if (! $date['year'] || ! $date['month'] || ! $date['day']
                || $date['error_count'] || $date['warning_count'] || isset($date['relative'])) {
                throw new FeedRenderException('Значение невозможно записать как дату.');
            }
            $value = new \DateTimeImmutable((string) $value, new \DateTimeZone(config('app.timezone')));
        }

        return $value->format(($binding['date_format'] ?? '') ?: DATE_ATOM);
    }

    private function boolean(mixed $value, array $binding): string
    {
        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($boolean === null) {
            throw new FeedRenderException('Значение невозможно записать как логическое.');
        }

        return $boolean ? ($binding['true_value'] ?? 'true') : ($binding['false_value'] ?? 'false');
    }
}
