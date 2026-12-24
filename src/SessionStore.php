<?php

declare(strict_types=1);

namespace Helium;

interface SessionStore
{
    /** Durée de vie après la dernière activité. */
    public const int TTL = 8 * 3600;

    /**
     * Enregistre le passage d'un visiteur sur une page.
     *
     * @param int|null $baseId page dont $pathId est une variante
     * @param bool $isPage faux pour un événement ou un clic, qui ne compte pas parmi les pages vues
     * @return array{string, bool, bool, bool, bool} UUID de session, première visite de cette adresse, première visite
     *                                         de la page toutes variantes confondues, session nouvelle,
     *                                               deuxième page de la session
     */
    public function visit(string $hash, int $siteId, int $pathId, ?int $baseId, bool $isPage, int $now): array;

    /** @return array<int, int> visiteurs actifs depuis cet instant, par identifiant de site */
    public function active(int $since): array;

    public function purge(int $now): void;
}
