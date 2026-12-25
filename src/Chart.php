<?php

declare(strict_types=1);

namespace Helium;

/** Géométrie de la courbe, dans un repère de 1000 × 100 étiré par le SVG. */
final readonly class Chart
{
    public int $max;

    /**
     * @param list<array<string, int|string>> $series
     * @param list<string> $metrics valeurs tracées
     */
    public function __construct(private array $series, array $metrics = ['visitors', 'views'])
    {
        $this->max = self::ceiling(max(2, ...array_merge(...array_map(static fn (string $metric): array => array_column($series, $metric), $metrics))));
    }

    public function path(string $metric): string
    {
        $last = max(1, count($this->series) - 1);
        $points = [];
        foreach ($this->series as $i => $point) {
            $points[] = round($i * 1000 / $last, 1) . ' ' . round(100 - $point[$metric] * 100 / $this->max, 1);
        }

        // Le segment nul final rend visible une courbe d'un seul point.
        return 'M' . implode('L', $points) . 'h0';
    }

    /** @return list<string> premier, milieu et dernier libellés */
    public function labels(): array
    {
        $labels = array_column($this->series, 'label');
        $last = count($labels) - 1;

        return $last < 2 ? $labels : [$labels[0], $labels[intdiv($last, 2)], $labels[$last]];
    }

    /** Maximum d'axe rond et pair, pour que la graduation du milieu soit entière. */
    private static function ceiling(int $highest): int
    {
        $power = 10 ** (strlen((string) $highest) - 1);
        foreach ([1, 2, 4, 6, 8, 10] as $factor) {
            if ($factor * $power >= $highest && $factor * $power % 2 === 0) {
                return $factor * $power;
            }
        }

        return 10 * $power;
    }
}
