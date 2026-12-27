<?php

namespace App\Controller;

use App\Content\ContentKeys;
use App\Content\LayoutDraft;
use App\Content\LayoutRules;
use App\Entity\PageLayout;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** « Modifier le site » : les éditeurs et admins changent un brouillon, puis publient. Le public lit la version publiée. */
#[Route('/api', name: 'api_layout_')]
class LayoutController extends AbstractController
{
    private const KEPT_VERSIONS = 20;
    private const STALE = 'Le brouillon a été modifié ailleurs. Rechargez avant de continuer.';
    private const UNKNOWN = 'Contenu non reconnu.';

    public function __construct(private EntityManagerInterface $entityManager, private LayoutDraft $drafts)
    {
    }

    #[Route('/public/layout', name: 'public', methods: ['GET'])]
    public function published(): JsonResponse
    {
        return new JsonResponse($this->publishedLayout() ?? new \stdClass());
    }

    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout', name: 'show', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $draft = $this->drafts->read();
        $published = $this->publishedLayout();
        $live = $this->drafts->live();

        return new JsonResponse([
            'layout' => $draft['layout'] ?? $published,
            'content' => (object) ($draft['content'] ?? $live),
            'revision' => $draft['revision'] ?? 0,
            'stamp' => $draft['stamp'] ?? 0,
            'published' => ['layout' => $published, 'content' => (object) $live],
            'versions' => array_map(fn (PageLayout $version) => [
                'id' => $version->getId(),
                'publishedAt' => $version->getPublishedAt()?->format(\DateTimeInterface::ATOM),
                'author' => $version->getAuthor(),
            ], $this->versions(self::KEPT_VERSIONS)),
        ]);
    }

    /** Refusé si quelqu'un a enregistré depuis la révision connue : on n'écrase pas un collègue. */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/draft', name: 'save', methods: ['PUT'])]
    public function save(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        $layout = LayoutRules::clean($body['layout'] ?? null);
        $revision = $body['revision'] ?? null;
        if (!$layout || !\is_int($revision)) {
            return $this->refuse('Mise en page non reconnue.', 422);
        }

        $refusal = null;
        $saved = $this->drafts->change($this->publishedLayout(), function (array $draft) use ($body, $layout, $revision, &$refusal) {
            // Un constructeur plus ancien ne voit pas ces contenus : il les effacerait
            if (($body['features'] ?? 0) < $this->featuresOf($draft['layout'])) {
                $refusal = 'Le site a été mis à jour. Rechargez la page avant de continuer.';
            } elseif ($revision !== $draft['revision']) {
                $refusal = self::STALE;
            } else {
                return ['layout' => $layout, 'revision' => $revision + 1] + $draft;
            }

            return null;
        });

        return $saved ? new JsonResponse(['revision' => $saved['revision']]) : $this->refuse($refusal, 409);
    }

    /**
     * Un champ du brouillon, langue par langue : les langues non envoyées restent.
     * Une valeur null ou vide remet le texte d'origine.
     */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/content/{key}', name: 'content_save', methods: ['PUT'])]
    public function saveContent(string $key, Request $request): JsonResponse
    {
        $values = json_decode($request->getContent(), true)['values'] ?? null;
        if (!ContentKeys::exists($key) || !\is_array($values)) {
            return $this->refuse(self::UNKNOWN, 422);
        }
        $changes = [];
        foreach ($values as $locale => $value) {
            [$changes[$locale], $error] = ContentKeys::accept($key, (string) $locale, $value);
            if ($error) {
                return $this->refuse($error, 422);
            }
        }

        $draft = $this->drafts->change($this->publishedLayout(), function (array $draft) use ($key, $changes) {
            foreach ($changes as $locale => $value) {
                if (null === $value) {
                    unset($draft['content'][$locale][$key]);
                } else {
                    $draft['content'][$locale][$key] = $value;
                }
            }
            $draft['content'] = LayoutDraft::sorted($draft['content']);

            return $draft;
        });

        $kept = array_filter(array_map(fn (array $texts) => $texts[$key] ?? null, $draft['content']), 'is_string');

        return new JsonResponse(['key' => $key, 'values' => (object) $kept]);
    }

    /** Remet le texte d'origine dans toutes les langues, dans le brouillon. */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/content/{key}', name: 'content_reset', methods: ['DELETE'])]
    public function resetContent(string $key): Response
    {
        $this->drafts->change($this->publishedLayout(), function (array $draft) use ($key) {
            foreach (array_keys($draft['content']) as $locale) {
                unset($draft['content'][$locale][$key]);
            }
            $draft['content'] = LayoutDraft::sorted($draft['content']);

            return $draft;
        });

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /** Tous les textes d'un coup : reprise d'une ancienne version. Tout est accepté, ou rien. */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/content', name: 'content_replace', methods: ['PUT'])]
    public function replaceContent(Request $request): JsonResponse
    {
        $content = json_decode($request->getContent(), true)['content'] ?? null;
        if (!\is_array($content)) {
            return $this->refuse(self::UNKNOWN, 422);
        }
        $next = [];
        foreach ($content as $locale => $texts) {
            foreach (\is_array($texts) ? $texts : [null] as $key => $value) {
                if (!ContentKeys::exists((string) $key)) {
                    return $this->refuse(self::UNKNOWN, 422);
                }
                [$value, $error] = ContentKeys::accept((string) $key, (string) $locale, $value, stored: true);
                if ($error) {
                    return $this->refuse($error, 422);
                }
                if (null !== $value) {
                    $next[$locale][$key] = $value;
                }
            }
        }

        $next = LayoutDraft::sorted($next);
        $this->drafts->change($this->publishedLayout(), fn (array $draft) => ['content' => $next] + $draft);

        return new JsonResponse(['content' => (object) $next]);
    }

    /** Revient à ce qui est en ligne. */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/discard', name: 'discard', methods: ['POST'])]
    public function discard(Request $request): JsonResponse
    {
        $seen = json_decode($request->getContent(), true);
        $published = $this->publishedLayout();
        // On n'efface que ce qu'on a vu : un brouillon abandonné ne se retrouve pas
        $discarded = $this->drafts->change($published, fn (array $draft) => ($seen['revision'] ?? null) !== $draft['revision'] || ($seen['stamp'] ?? null) !== $draft['stamp']
            ? null
            : [
                'layout' => $published,
                'content' => $this->drafts->live(),
                // Un écran resté ouvert ne doit pas remettre ce qui vient d'être abandonné
                'revision' => $draft['revision'] + 1,
                'stamp' => $draft['stamp'],
            ]);

        return $discarded ? new JsonResponse(['discarded' => true]) : $this->refuse(self::STALE, 409);
    }

    /** Met en ligne le brouillon tel qu'il a été vu : disposition et textes ensemble. */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/publish', name: 'publish', methods: ['POST'])]
    public function publish(Request $request): JsonResponse
    {
        if (!$this->drafts->read()) {
            return $this->refuse('Rien à publier.', 422);
        }
        $seen = json_decode($request->getContent(), true);

        return $this->entityManager->getConnection()->transactional(function () use ($seen) {
            $draft = $this->drafts->read(true);
            if (($seen['revision'] ?? null) !== $draft['revision'] || ($seen['stamp'] ?? null) !== $draft['stamp']) {
                return $this->refuse(self::STALE, 409);
            }

            $data = LayoutDraft::encode(['layout' => $draft['layout'], 'content' => $draft['content']]);
            $this->entityManager->persist(PageLayout::published($data, $this->getUser()->getUserIdentifier()));
            $this->drafts->putLive($draft['content']);
            $this->entityManager->flush();

            foreach (\array_slice($this->versions(), self::KEPT_VERSIONS) as $old) {
                $this->entityManager->remove($old);
            }
            $this->entityManager->flush();

            return new JsonResponse(['published' => true]);
        });
    }

    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/versions/{id}', name: 'version', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function version(int $id): JsonResponse
    {
        $version = $this->entityManager->find(PageLayout::class, $id);
        if (!$version || !$version->getPublishedAt()) {
            return $this->refuse('Version introuvable.', 404);
        }
        $content = $version->getContent();

        return new JsonResponse(['layout' => $version->getLayout(), 'content' => null === $content ? null : (object) $content]);
    }

    /** Ce qu'un constructeur doit savoir afficher : 2 = sections libres, 3 = réglages de style. */
    private function featuresOf(?array $layout): int
    {
        $needed = 0;
        foreach ($layout['sections'] ?? [] as $section) {
            $elements = array_merge(...($section['columns'] ?? [[]]));
            if (isset($section['style']) || array_filter($elements, fn (array $e) => isset($e['style']) || 'xl' === ($e['size'] ?? null))) {
                return 3;
            }
            if ('free' === ($section['type'] ?? null)) {
                $needed = 2;
            }
        }

        return $needed;
    }

    private function publishedLayout(): ?array
    {
        return ($this->versions(1)[0] ?? null)?->getLayout();
    }

    /** @return list<PageLayout> de la plus récente à la plus ancienne */
    private function versions(?int $limit = null): array
    {
        return $this->entityManager->getRepository(PageLayout::class)->findBy(['slot' => null], ['id' => 'DESC'], $limit);
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }
}
