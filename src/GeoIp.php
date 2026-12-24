<?php

declare(strict_types=1);

namespace Helium;

/** Pays d'une adresse IP, à partir de la base DB-IP Lite Country importée localement. */
final readonly class GeoIp
{
    private const string URL = 'https://download.db-ip.com/free/dbip-country-lite-%s.csv.gz';

    public function __construct(private Database $db, private Settings $settings)
    {
    }

    public function country(string $ip): ?string
    {
        $key = self::key($ip);
        if ($key === null) {
            return null;
        }
        $range = $this->db->row(
            'SELECT ip_to, country FROM geo_ranges WHERE ip_from <= ? ORDER BY ip_from DESC LIMIT 1',
            [$key],
        );

        return $range !== null && $range['ip_to'] >= $key ? $range['country'] : null;
    }

    public function isInstalled(): bool
    {
        return $this->db->value('SELECT 1 FROM geo_ranges LIMIT 1') !== null;
    }

    /**
     * Installe l'édition du mois, ou la précédente si elle n'est pas encore parue.
     *
     * @return bool faux si la base est déjà à jour
     */
    public function update(int $now): bool
    {
        $installed = $this->isInstalled() ? $this->settings->get('geoip_edition') : null;
        $file = tempnam(sys_get_temp_dir(), 'helium');
        try {
            foreach (['first day of this month', 'first day of last month'] as $month) {
                $edition = (new \DateTimeImmutable("@$now"))->modify($month)->format('Y-m');
                if ($edition === $installed) {
                    return false;
                }
                if (@copy(sprintf(self::URL, $edition), $file)) {
                    $this->import($file);
                    $this->settings->set('geoip_edition', $edition);

                    return true;
                }
            }
            throw new \RuntimeException('Téléchargement impossible depuis db-ip.com');
        } finally {
            unlink($file);
        }
    }

    /**
     * Remplace la base par le contenu d'un CSV « début,fin,pays », compressé ou non.
     *
     * @return int nombre de plages importées
     */
    public function import(string $file): int
    {
        $handle = is_file($file) ? gzopen($file, 'r') : false;
        if ($handle === false) {
            throw new \RuntimeException("Fichier illisible : $file");
        }

        return $this->db->transaction(function () use ($handle, $file): int {
            $this->db->run('DELETE FROM geo_ranges');
            $insert = $this->db->prepare(
                'INSERT INTO geo_ranges (ip_from, ip_to, country) VALUES (?, ?, ?)
                 ON CONFLICT (ip_from) DO NOTHING',
            );
            $count = 0;
            while (($line = fgetcsv($handle, escape: '')) !== false) {
                $from = self::key($line[0] ?? '');
                $to = self::key($line[1] ?? '');
                // ZZ : plage non attribuée.
                if ($from === null || $to === null || !preg_match('/^[A-Z]{2}$/', $line[2] ?? '') || $line[2] === 'ZZ') {
                    continue;
                }
                $insert->execute([$from, $to, $line[2]]);
                $count++;
            }
            if ($count === 0) {
                throw new \RuntimeException("Aucune plage d'IP dans $file");
            }

            return $count;
        });
    }

    /** Clé triable : version puis adresse en hexadécimal, réduite au réseau /64 en IPv6. */
    public static function key(string $ip): ?string
    {
        $binary = filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : false;
        if ($binary === false) {
            return null;
        }

        if (str_starts_with($binary, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            $binary = substr($binary, 12);
        }

        return strlen($binary) === 4 ? '4' . bin2hex($binary) : '6' . bin2hex(substr($binary, 0, 8));
    }
}
