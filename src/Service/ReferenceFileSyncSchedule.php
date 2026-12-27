<?php

namespace App\Service;

/**
 * Planification du service permanent de synchronisation des fichiers de
 * référence.
 *
 * Créneaux horaires en UTC : 01:00 et 04:00 (le second sert de rattrapage /
 * nouvel essai si le premier n'a pas abouti). Aucun run n'est autorisé entre
 * 06:00 UTC et 20:00 UTC.
 */
class ReferenceFileSyncSchedule
{
    public const TIMEZONE = 'UTC';
    /** @var int[] Créneaux quotidiens (heures UTC). */
    public const SLOT_HOURS = [1, 4];
    public const BLOCKED_START_HOUR = 6;
    public const BLOCKED_END_HOUR = 20;

    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));
    }

    public static function ensureUtc(\DateTimeInterface $date): \DateTimeImmutable
    {
        $timezone = new \DateTimeZone(self::TIMEZONE);
        if ($date instanceof \DateTimeImmutable) {
            return $date->setTimezone($timezone);
        }

        return \DateTimeImmutable::createFromInterface($date)->setTimezone($timezone);
    }

    public static function isBlocked(\DateTimeInterface $date): bool
    {
        $hour = (int) self::ensureUtc($date)->format('G');

        return $hour >= self::BLOCKED_START_HOUR && $hour < self::BLOCKED_END_HOUR;
    }

    /**
     * Fenêtre effective d'exécution : 01:00 -> 06:00 UTC (créneaux à 01:00 et
     * 04:00, rattrapage possible après un créneau jusqu'à 06:00). Aucun run
     * entre 06:00 et 20:00 UTC, ni entre 20:00 et 01:00 UTC (on attend le
     * créneau du lendemain à 01:00).
     */
    public static function isWithinRunWindow(\DateTimeInterface $date): bool
    {
        $hour = (int) self::ensureUtc($date)->format('G');

        return $hour >= self::SLOT_HOURS[0] && $hour < self::BLOCKED_START_HOUR;
    }

    /**
     * Dernier créneau planifié <= $date pour la date UTC courante, ou null si
     * aucun créneau de la journée n'est encore passé.
     */
    public static function latestSlotAtOrBefore(\DateTimeInterface $date): ?\DateTimeImmutable
    {
        $utc = self::ensureUtc($date);
        $candidate = null;
        foreach (self::SLOT_HOURS as $hour) {
            $slot = $utc->setTime($hour, 0, 0);
            if ($slot <= $utc) {
                $candidate = $slot;
            }
        }

        return $candidate;
    }

    /**
     * Prochain créneau strictement après $date (le lendemain 01:00 UTC si
     * tous les créneaux du jour sont passés).
     */
    public static function nextSlotAfter(\DateTimeInterface $date): \DateTimeImmutable
    {
        $utc = self::ensureUtc($date);
        foreach (self::SLOT_HOURS as $hour) {
            $slot = $utc->setTime($hour, 0, 0);
            if ($slot > $utc) {
                return $slot;
            }
        }

        return $utc->modify('+1 day')->setTime(self::SLOT_HOURS[0], 0, 0);
    }

    /**
     * Un run est dû si :
     *  - nous ne sommes pas dans la plage bloquée 06:00–20:00 UTC ;
     *  - aucun run n'a encore réussi aujourd'hui (date UTC) ;
     *  - un créneau du jour est déjà passé ;
     *  - aucun essai n'a eu lieu depuis ce dernier créneau.
     */
    public static function isRunDue(\DateTimeInterface $now, ?\DateTimeInterface $lastAttemptAt, ?string $lastSuccessDate): bool
    {
        $utc = self::ensureUtc($now);
        if (!self::isWithinRunWindow($utc)) {
            return false;
        }
        if ($lastSuccessDate === $utc->format('Y-m-d')) {
            return false;
        }
        $latestSlot = self::latestSlotAtOrBefore($utc);
        if (null === $latestSlot) {
            return false;
        }
        if (null === $lastAttemptAt) {
            return true;
        }

        return self::ensureUtc($lastAttemptAt) < $latestSlot;
    }

    /**
     * Prochain moment où le service doit agir : immédiatement ($now) si un run
     * est dû, sinon le prochain créneau utile.
     */
    public static function nextActionTime(\DateTimeInterface $now, ?\DateTimeInterface $lastAttemptAt, ?string $lastSuccessDate): \DateTimeImmutable
    {
        $utc = self::ensureUtc($now);
        if (self::isRunDue($utc, $lastAttemptAt, $lastSuccessDate)) {
            return $utc;
        }
        if ($lastSuccessDate === $utc->format('Y-m-d')) {
            return $utc->modify('+1 day')->setTime(self::SLOT_HOURS[0], 0, 0);
        }

        return self::nextSlotAfter($utc);
    }
}
