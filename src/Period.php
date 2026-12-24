<?php

declare(strict_types=1);

namespace Helium;

/** Période affichée, alignée sur les jours du fuseau configuré et terminée maintenant. */
final readonly class Period
{
    public const array LABELS = [
        'today' => 'Aujourd’hui',
        '7d' => '7 jours',
        '30d' => '30 jours',
        '90d' => '90 jours',
        '12m' => '12 mois',
    ];

    private const array SPECS = [
        'today' => ['today', '1 day', 'hour'],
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
        $to = new \DateTimeImmutable(date('Y-m-d H:i:s', $now));

        return new self($key, $to->modify($start), $to, $length, $step);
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
        for ($at = $this->from; $at <= $this->to; $at = $at->modify("+1 $this->step")) {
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
