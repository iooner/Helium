<?php

declare(strict_types=1);

namespace Helium;

/** Problème d'installation dont le message peut être affiché au visiteur. */
final class SetupError extends \RuntimeException
{
    /** Traduit une erreur de base. Le message d'origine, qui peut nommer l'utilisateur, reste dans le journal. */
    public static function fromDatabase(\PDOException $e): self
    {
        $message = $e->getMessage();
        $cause = match (true) {
            str_contains($message, 'password authentication failed'),
            str_contains($message, 'no password supplied'),
            preg_match('/role ".*" does not exist/', $message) === 1 => "l'utilisateur ou le mot de passe est refusé.",
            str_contains($message, 'does not exist') && str_contains($message, 'database ') =>
                "la base n'existe pas. Vérifiez son nom complet, préfixe compris.",
            str_contains($message, 'no pg_hba.conf entry') =>
                'le serveur refuse cet utilisateur pour cette base. Vérifiez les deux noms et leur association.',
            str_contains($message, 'could not translate host name'),
            str_contains($message, 'Connection refused'),
            str_contains($message, 'No such file or directory'),
            str_contains($message, 'timeout expired') => 'le serveur est injoignable. Vérifiez « host » et « port ».',
            str_contains($message, 'missing "="') => 'la ligne « dsn » est mal écrite ou incomplète.',
            str_contains($message, 'permission denied') =>
                "l'utilisateur n'a pas le droit de créer des tables. Donnez-lui tous les droits sur la base.",
            default => 'cause inattendue (code ' . $e->getCode() . "). Le détail est dans le journal d'erreurs PHP.",
        };

        return new self("Base de données : $cause Réglages dans config.php.", previous: $e);
    }
}
