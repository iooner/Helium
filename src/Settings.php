<?php

declare(strict_types=1);

namespace Helium;

/** Réglages internes de l'installation. */
final readonly class Settings
{
    public function __construct(private Database $db)
    {
    }

    public function get(string $name): ?string
    {
        return $this->db->value('SELECT value FROM settings WHERE name = ?', [$name]);
    }

    public function set(string $name, string $value): void
    {
        $this->db->run(
            'INSERT INTO settings (name, value) VALUES (?, ?) ON CONFLICT (name) DO UPDATE SET value = excluded.value',
            [$name, $value],
        );
    }

    /** Vrai si les pages en erreur ne comptent pas dans les statistiques affichées. */
    public function ignoresErrors(): bool
    {
        return $this->get('ignore_errors') === '1';
    }

    public function ignoreErrors(bool $isOn): void
    {
        $this->set('ignore_errors', $isOn ? '1' : '0');
    }

    /** Jeton secret de l'adresse cron, créé à la première lecture. */
    public function cronToken(): string
    {
        $this->db->run(
            'INSERT INTO settings (name, value) VALUES (?, ?) ON CONFLICT (name) DO NOTHING',
            ['cron_token', bin2hex(random_bytes(16))],
        );

        return $this->get('cron_token');
    }
}
