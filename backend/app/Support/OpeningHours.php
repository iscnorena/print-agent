<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A shop's weekly hours: per day an opening and a closing time ("09:00",
 * "18:00"), or null when it does not open. Times are the shop's local time.
 */
final readonly class OpeningHours
{
    /** Days as stored, Monday first (Carbon's dayOfWeekIso - 1). */
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public const DAY_NAMES = ['mon' => 'lunes', 'tue' => 'martes', 'wed' => 'miércoles', 'thu' => 'jueves', 'fri' => 'viernes', 'sat' => 'sábado', 'sun' => 'domingo'];

    /**
     * @param  array<string, array{0: string, 1: string}|null>  $days
     */
    private function __construct(public array $days) {}

    /**
     * From what is stored; days missing or malformed count as closed. Nothing stored: 9 to 6 every day.
     *
     * @param  array<string, mixed>|null  $stored
     */
    public static function from(?array $stored): self
    {
        if ($stored === null) {
            return self::everyDay('09:00', '18:00');
        }

        $days = [];
        foreach (self::DAYS as $day) {
            $hours = $stored[$day] ?? null;
            $days[$day] = is_array($hours) && self::isTime($hours[0] ?? null) && self::isTime($hours[1] ?? null) && $hours[0] < $hours[1]
                ? [$hours[0], $hours[1]]
                : null;
        }

        return new self($days);
    }

    public static function everyDay(string $open, string $close): self
    {
        return new self(array_fill_keys(self::DAYS, [$open, $close]));
    }

    public static function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    public function on(CarbonInterface $local): ?array
    {
        return $this->days[self::DAYS[$local->dayOfWeekIso - 1]];
    }

    public function isOpenAt(CarbonInterface $local): bool
    {
        $hours = $this->on($local);
        $time = $local->format('H:i');

        return $hours !== null && $time >= $hours[0] && $time < $hours[1];
    }

    /**
     * The next time the shop opens, from a moment (itself, if it is open then). Null when it never opens.
     */
    public function nextOpening(CarbonInterface $local): ?CarbonImmutable
    {
        $local = CarbonImmutable::instance($local);
        if ($this->isOpenAt($local)) {
            return $local;
        }

        for ($offset = 0; $offset <= 7; $offset++) {
            $day = $local->addDays($offset);
            $hours = $this->on($day);
            if ($hours === null) {
                continue;
            }
            [$hour, $minute] = array_map(intval(...), explode(':', $hours[0]));
            $opening = $day->setTime($hour, $minute);
            if ($opening > $local) {
                return $opening;
            }
        }

        return null;
    }

    /**
     * "lunes a viernes de 9 am a 6 pm, sábado de 9 am a 2 pm y domingo cerrado".
     */
    public function text(): string
    {
        $groups = [];
        foreach (self::DAYS as $day) {
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['hours'] === $this->days[$day]) {
                $groups[$last]['to'] = $day;
            } else {
                $groups[] = ['from' => $day, 'to' => $day, 'hours' => $this->days[$day]];
            }
        }

        $parts = array_map(function (array $group): string {
            $from = self::DAY_NAMES[$group['from']];
            $to = self::DAY_NAMES[$group['to']];
            $days = match (true) {
                $group['from'] === $group['to'] => $from,
                array_search($group['to'], self::DAYS, true) - array_search($group['from'], self::DAYS, true) === 1 => "{$from} y {$to}",
                default => "{$from} a {$to}",
            };

            return $group['hours'] === null ? "{$days} cerrado" : "{$days} de ".self::time($group['hours'][0]).' a '.self::time($group['hours'][1]);
        }, $groups);

        return count($parts) === 1 ? $parts[0] : implode(', ', array_slice($parts, 0, -1)).' y '.end($parts);
    }

    /**
     * "09:00" → "9 am", "14:30" → "2:30 pm", "12:00" → "12 pm".
     */
    public static function time(string $time): string
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $time));
        $suffix = $hour < 12 ? 'am' : 'pm';
        $hour = $hour % 12 === 0 ? 12 : $hour % 12;

        return $hour.($minute > 0 ? sprintf(':%02d', $minute) : '')." {$suffix}";
    }

    /**
     * "hoy a las 9 am", "mañana a las 9 am", "el lunes a las 9 am".
     */
    public static function when(CarbonInterface $opening, CarbonInterface $now): string
    {
        $days = (int) $now->copy()->startOfDay()->diffInDays($opening->copy()->startOfDay());
        $day = match ($days) {
            0 => 'hoy',
            1 => 'mañana',
            default => 'el '.self::DAY_NAMES[self::DAYS[$opening->dayOfWeekIso - 1]],
        };
        $time = self::time($opening->format('H:i'));

        return "{$day} a la".(str_starts_with($time, '1 ') ? '' : 's')." {$time}";
    }

    /**
     * @return array<string, array{0: string, 1: string}|null>
     */
    public function toArray(): array
    {
        return $this->days;
    }
}
