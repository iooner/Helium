<?php

declare(strict_types=1);

namespace Helium;

/** Période affichée, alignée sur les jours du fuseau configuré. Elle s'arrête maintenant, ou à la fin de son dernier jour s'il est passé. */
final readonly class Period
{
    public const array LABELS = [
        'yesterday' => 'Hier',
        'today' => 'Aujourd’hui',
        '7d' => '7 jours',
        '30d' => '1 mois',
        '90d' => '3 mois',
        '12m' => '12 mois',
        'all' => 'Tout',
    ];

    /** Au-delà, la courbe passe d'un point par jour à un point par mois. */
    private const int MAX_DAYS = 92;

    /** Début, durée, pas de la courbe, et fin si ce n'est pas maintenant. */
    private const array SPECS = [
        'today' => ['today', '1 day', 'hour'],
        'yesterday' => ['yesterday', '1 day', 'hour', 'today -1 second'],
        '7d' => ['today -6 days', '7 days', 'day'],
        '30d' => ['today -29 days', '30 days', 'day'],
        '90d' => ['today -89 days', '90 days', 'day'],
        '12m' => ['first day of this month midnight -11 months', '12 months', 'month'],
    ];

    private function __construct(
        public string $key,
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        private string $length,
        private string $step,
    ) {
    }

    public static function fromKey(string $key, int $now): self
    {
        $key = isset(self::SPECS[$key]) ? $key : '7d';
        [$start, $length, $step] = self::SPECS[$key];
        $end = self::SPECS[$key][3] ?? 'now';
        $at = new \DateTimeImmutable(date('Y-m-d H:i:s', $now));

        return new self($key, $at->modify($start), $at->modify($end), $length, $step);
    }

    /**
     * Période choisie sur le dashboard : une clé de LABELS, ou « custom » avec ses deux dates.
     *
     * @param int $first instant de la première donnée
     */
    public static function choose(string $key, string $from, string $to, int $now, int $first): self
    {
        return match ($key) {
            'all' => self::between($key, '', '', $now, $first),
            'custom' => self::between($key, $from, $to, $now, $first),
            default => self::fromKey($key, $now),
        };
    }

    /** Du premier au dernier jour compris, remis dans l'ordre et entre la première donnée et aujourd'hui. Une date invalide vaut cette limite. */
    private static function between(string $key, string $from, string $to, int $now, int $first): self
    {
        $today = date('Y-m-d', $now);
        $oldest = date('Y-m-d', min($first, $now));
        $days = [self::isDate($from) ? $from : $oldest, self::isDate($to) ? $to : $today];
        sort($days);
        [$start, $end] = array_map(static fn (string $day): string => min($today, max($oldest, $day)), $days);

        $from = new \DateTimeImmutable($start);
        $to = new \DateTimeImmutable($end === $today ? date('Y-m-d H:i:s', $now) : "$end 23:59:59");
        $count = $from->diff(new \DateTimeImmutable($end))->days + 1;

        return new self($key, $from, $to, "$count days", match (true) {
            $count === 1 => 'hour',
            $count <= self::MAX_DAYS => 'day',
            default => 'month',
        });
    }

    private static function isDate(string $day): bool
    {
        return preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $day, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /** @return array<string, string> paramètres d'URL qui redonnent cette période */
    public function query(): array
    {
        return ['period' => $this->key] + ($this->key === 'custom' ? $this->days() : []);
    }

    /** @return array{from: string, to: string} premier et dernier jours */
    public function days(): array
    {
        return ['from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d')];
    }

    /** Même durée, juste avant, arrêtée au même moment pour rester comparable. */
    public function previous(): self
    {
        return new self(
            $this->key,
            $this->from->modify("-$this->length"),
            $this->to->modify("-$this->length"),
            $this->length,
            $this->step,
        );
    }

    /** @return array<string, string> clé et libellé de chaque point de la courbe */
    public function buckets(): array
    {
        $buckets = [];
        // Un mois entamé a son point : partir du 31 sauterait les mois plus courts.
        $start = $this->step === 'month' ? $this->from->modify('first day of this month') : $this->from;
        for ($at = $start; $at <= $this->to; $at = $at->modify("+1 $this->step")) {
            $buckets[$this->bucket($at->getTimestamp())] = match ($this->step) {
                'hour' => $at->format('G \h'),
                'day' => $at->format('d/m'),
                'month' => $at->format('m/Y'),
            };
        }

        return $buckets;
    }

    /** Clé du point auquel appartient un instant. */
    public function bucket(int $timestamp): string
    {
        return date(match ($this->step) {
            'hour' => 'Y-m-d H',
            'day' => 'Y-m-d',
            'month' => 'Y-m',
        }, $timestamp);
    }
}
