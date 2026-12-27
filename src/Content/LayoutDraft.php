<?php

namespace App\Content;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Le brouillon du site : disposition de l'accueil et textes, dans la ligne `slot = draft` de `page_layout`.
 * Le public lit `site_content` et la dernière version publiée ; seule la publication les change.
 *
 * `revision` suit la disposition (on n'écrase pas celle d'un collègue), `stamp` tout changement
 * (on ne publie que ce qu'on a vu).
 */
class LayoutDraft
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, array<string, string>> les textes en ligne, par langue puis par clé */
    public function live(): array
    {
        $content = [];
        foreach ($this->connection->fetchAllAssociative('SELECT content_key, locale, value FROM site_content') as $row) {
            $content[$row['locale']][$row['content_key']] = $row['value'];
        }

        return self::sorted($content);
    }

    /** @return array{layout: ?array<string, mixed>, content: array<string, array<string, string>>, revision: int, stamp: int}|null */
    public function read(bool $lock = false): ?array
    {
        $row = $this->connection->fetchAssociative("SELECT data, revision FROM page_layout WHERE slot = 'draft'".($lock ? ' FOR UPDATE' : ''));
        if (!$row) {
            return null;
        }
        $data = json_decode($row['data'], true);
        // Brouillon d'avant les textes : la disposition seule
        if (isset($data['format'])) {
            $data = ['layout' => $data];
        }

        return [
            'layout' => $data['layout'] ?? null,
            'content' => isset($data['content']) ? self::sorted($data['content']) : $this->live(),
            'revision' => (int) $row['revision'],
            'stamp' => $data['stamp'] ?? 0,
        ];
    }

    /**
     * Modifie le brouillon, créé au besoin à partir de ce qui est en ligne. La ligne est verrouillée :
     * deux enregistrements simultanés ne s'effacent pas.
     *
     * @param \Closure(array): ?array $change reçoit le brouillon, rend le nouveau, ou null pour ne rien écrire
     * @param ?array<string, mixed>   $published disposition en ligne, point de départ d'un nouveau brouillon
     *
     * @return array<string, mixed>|null le brouillon écrit
     */
    public function change(?array $published, \Closure $change): ?array
    {
        return $this->connection->transactional(function () use ($published, $change) {
            if (!$this->read()) {
                try {
                    $this->connection->insert('page_layout', [
                        'slot' => 'draft',
                        'data' => self::encode(['layout' => $published, 'content' => $this->live(), 'stamp' => 0]),
                        'revision' => 0,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    // Créé à l'instant par un collègue
                }
            }
            $next = $change($this->read(true));
            if (null !== $next) {
                ++$next['stamp'];
                $this->connection->executeStatement("UPDATE page_layout SET data = ?, revision = ? WHERE slot = 'draft'", [
                    self::encode(['layout' => $next['layout'], 'content' => $next['content'], 'stamp' => $next['stamp']]),
                    $next['revision'],
                ]);
            }

            return $next;
        });
    }

    /** Remplace les textes en ligne. À appeler dans la transaction de publication. */
    public function putLive(array $content): void
    {
        $this->connection->executeStatement('DELETE FROM site_content');
        foreach ($content as $locale => $texts) {
            foreach ($texts as $key => $value) {
                $this->connection->insert('site_content', ['content_key' => $key, 'locale' => $locale, 'value' => $value]);
            }
        }
    }

    /** Une langue ou une clé vide n'est pas gardée, et l'ordre ne dépend pas de la saisie. */
    public static function sorted(array $content): array
    {
        $content = array_filter($content);
        ksort($content);
        foreach ($content as &$texts) {
            ksort($texts);
        }

        return $content;
    }

    public static function encode(array $data): string
    {
        $data['content'] = (object) $data['content'];

        return json_encode($data);
    }
}
