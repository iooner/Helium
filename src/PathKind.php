<?php

declare(strict_types=1);

namespace Helium;

/** Ce que désigne une ligne de paths (colonne is_event). */
enum PathKind: int
{
    case Page = 0;
    case Event = 1;
    case Link = 2;
    case Download = 3;
    /** Appel d'un service (Calls), sans visiteur. */
    case Call = 4;

    public function label(): string
    {
        return match ($this) {
            self::Page => 'Page',
            self::Event => 'Événement',
            self::Link => 'Lien sortant',
            self::Download => 'Téléchargement',
            self::Call => 'Appel',
        };
    }
}
