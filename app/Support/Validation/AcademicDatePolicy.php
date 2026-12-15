<?php

namespace App\Support\Validation;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class AcademicDatePolicy
{
    public const TIMEZONE = 'America/La_Paz';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }

    public static function simulationWindow(?string $date, ?string $start, ?string $end): array
    {
        try {
            if (! $date || ! $start || ! $end || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                || ! preg_match('/^\d{2}:\d{2}(:\d{2})?$/D', $start) || ! preg_match('/^\d{2}:\d{2}(:\d{2})?$/D', $end)) {
                throw new \InvalidArgumentException;
            }
            $from = CarbonImmutable::parse($date.' '.$start, self::TIMEZONE);
            $until = CarbonImmutable::parse($date.' '.$end, self::TIMEZONE);
            if ($from->format('Y-m-d H:i') !== $date.' '.substr($start, 0, 5) || $until->format('Y-m-d H:i') !== $date.' '.substr($end, 0, 5) || $until->lte($from)) {
                throw new \InvalidArgumentException;
            }

            return [$from, $until];
        } catch (\Throwable) {
            throw ValidationException::withMessages(['hora_fin_sim' => 'Indique fecha y ventana válidas; el fin debe ser posterior al inicio.']);
        }
    }

    public static function validateSimulationSchedule(?string $date, ?string $start, ?string $end, bool $todayException): void
    {
        [$from] = self::simulationWindow($date, $start, $end);
        $now = self::now();
        if ($from->startOfDay()->lt($now->startOfDay()) || ($from->isSameDay($now) && (! $todayException || $from->lte($now)))) {
            throw ValidationException::withMessages(['fecha_sim' => 'Planifique desde mañana. Hoy requiere excepción autorizada y un inicio estrictamente futuro.']);
        }
        if ($todayException && ! $from->isSameDay($now)) {
            throw ValidationException::withMessages(['excepcion_hoy' => 'La excepción corresponde exclusivamente a la fecha académica de hoy.']);
        }
    }

    public static function withinSimulationWindow(?string $date, ?string $start, ?string $end): bool
    {
        try {
            [$from, $until] = self::simulationWindow($date, $start, $end);
            $now = self::now();

            return $now->gte($from) && $now->lt($until);
        } catch (ValidationException) {
            return false;
        }
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    public static function todayString(): string
    {
        return self::today()->toDateString();
    }

    public static function tomorrowString(): string
    {
        return self::tomorrow()->toDateString();
    }

    public static function tomorrow(): CarbonImmutable
    {
        return self::today()->addDay();
    }

    public static function isTomorrowOrLater(string $date): bool
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE)
            ->gte(self::today()->addDay());
    }

    public static function isStrictlyAfter(string $date, string $reference): bool
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE)
            ->gt(CarbonImmutable::createFromFormat('!Y-m-d', $reference, self::TIMEZONE));
    }
}
