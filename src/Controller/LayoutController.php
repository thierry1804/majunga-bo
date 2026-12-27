<?php

namespace App\Controller;

use App\Content\LayoutRules;
use App\Entity\PageLayout;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Mise en page de l'accueil : lecture publique de la version publiée, composition par les éditeurs et admins. */
#[Route('/api', name: 'api_layout_')]
class LayoutController extends AbstractController
{
    private const KEPT_VERSIONS = 20;
    private const STALE = 'Le brouillon a été modifié ailleurs. Rechargez avant de continuer.';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[Route('/public/layout', name: 'public', methods: ['GET'])]
    public function published(): JsonResponse
    {
        $latest = $this->versions(1)[0] ?? null;

        return new JsonResponse($latest ? $latest->getLayout() : new \stdClass());
    }

    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout', name: 'show', methods: ['GET'])]
    public function show(): JsonResponse
    {
        $draft = $this->draft();
        $current = $draft ?? $this->versions(1)[0] ?? null;

        return new JsonResponse([
            'layout' => $current?->getLayout(),
            'revision' => $draft?->getRevision() ?? 0,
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

        // Un constructeur plus ancien ne voit pas ces contenus : il les effacerait
        if (($body['features'] ?? 0) < $this->featuresOf($this->draft())) {
            return $this->refuse('Le site a été mis à jour. Rechargez la page avant de continuer.', 409);
        }

        $connection = $this->entityManager->getConnection();
        $data = json_encode($layout);
        if (0 === $revision) {
            try {
                $connection->insert('page_layout', ['slot' => 'draft', 'data' => $data, 'revision' => 1]);
            } catch (UniqueConstraintViolationException) {
                return $this->refuse(self::STALE, 409);
            }
        } else {
            // Comparaison et écriture en une seule requête
            $changed = $connection->executeStatement(
                "UPDATE page_layout SET data = ?, revision = revision + 1 WHERE slot = 'draft' AND revision = ?",
                [$data, $revision],
            );
            if (!$changed) {
                return $this->refuse(self::STALE, 409);
            }
        }

        return new JsonResponse(['revision' => $revision + 1]);
    }

    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/publish', name: 'publish', methods: ['POST'])]
    public function publish(Request $request): JsonResponse
    {
        $draft = $this->draft();
        if (!$draft) {
            return $this->refuse('Rien à publier.', 422);
        }
        if ((json_decode($request->getContent(), true)['revision'] ?? null) !== $draft->getRevision()) {
            return $this->refuse(self::STALE, 409);
        }

        $this->entityManager->persist(PageLayout::published($draft->getData(), $this->getUser()->getUserIdentifier()));
        $this->entityManager->flush();

        foreach (\array_slice($this->versions(), self::KEPT_VERSIONS) as $old) {
            $this->entityManager->remove($old);
        }
        $this->entityManager->flush();

        return new JsonResponse(['published' => true]);
    }

    #[IsGranted('ROLE_EDITOR')]
    #[Route('/layout/versions/{id}', name: 'version', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function version(int $id): JsonResponse
    {
        $version = $this->entityManager->find(PageLayout::class, $id);

        return $version && $version->getPublishedAt()
            ? new JsonResponse(['layout' => $version->getLayout()])
            : $this->refuse('Version introuvable.', 404);
    }

    /** Ce qu'un constructeur doit savoir afficher : 2 = sections libres, 3 = réglages de style. */
    private function featuresOf(?PageLayout $draft): int
    {
        $needed = 0;
        foreach ($draft?->getLayout()['sections'] ?? [] as $section) {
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

    private function draft(): ?PageLayout
    {
        $draft = $this->entityManager->getRepository(PageLayout::class)->findOneBy(['slot' => 'draft']);
        // La révision est mise à jour en SQL direct : relire la ligne
        if ($draft) {
            $this->entityManager->refresh($draft);
        }

        return $draft;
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
