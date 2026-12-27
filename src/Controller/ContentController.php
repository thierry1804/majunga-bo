<?php

namespace App\Controller;

use App\Content\ContentKeys;
use App\Content\PageSanitizer;
use App\Entity\SiteContent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api', name: 'api_content_')]
class ContentController extends AbstractController
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** `{ "fr": { "hero.title": "…" }, "*": { "contact.phone": "…" } }` */
    #[Route('/public/content', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $content = [];
        foreach ($this->entityManager->getRepository(SiteContent::class)->findAll() as $row) {
            $content[$row->getLocale()][$row->getKey()] = $row->getValue();
        }

        return new JsonResponse((object) $content);
    }

    /**
     * Ne touche qu'aux langues envoyées, pour ne pas effacer la saisie d'un collègue.
     * Une valeur null ou vide remet le texte d'origine.
     */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/content/{key}', name: 'save', methods: ['PUT'])]
    public function save(string $key, Request $request): JsonResponse
    {
        $values = json_decode($request->getContent(), true)['values'] ?? null;
        if (!ContentKeys::exists($key) || !\is_array($values)) {
            return $this->refuse('Contenu non reconnu.');
        }

        $changes = [];
        foreach ($values as $locale => $value) {
            if (null !== $value && !\is_string($value)) {
                return $this->refuse('Valeur invalide.');
            }
            $value = trim((string) $value);
            if ('' !== $value && $error = ContentKeys::check($key, (string) $locale, $value)) {
                return $this->refuse($error);
            }
            if ('' !== $value && ContentKeys::isPage($key)) {
                $value = PageSanitizer::clean($value);
            }
            $changes[$locale] = '' === $value ? null : $value;
        }

        return new JsonResponse(['key' => $key, 'values' => (object) $this->apply($key, $changes)]);
    }

    #[IsGranted('ROLE_EDITOR')]
    #[Route('/content/{key}', name: 'reset', methods: ['DELETE'])]
    public function reset(string $key): Response
    {
        foreach ($this->entityManager->getRepository(SiteContent::class)->findBy(['key' => $key]) as $row) {
            $this->entityManager->remove($row);
        }
        $this->entityManager->flush();

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * @param array<string, ?string> $changes par langue
     *
     * @return array<string, string> ce qui reste personnalisé pour cette clé
     */
    private function apply(string $key, array $changes): array
    {
        $kept = [];
        foreach ($this->entityManager->getRepository(SiteContent::class)->findBy(['key' => $key]) as $row) {
            $locale = $row->getLocale();
            if (!\array_key_exists($locale, $changes)) {
                $kept[$locale] = $row->getValue();
            } elseif (null === $changes[$locale]) {
                $this->entityManager->remove($row);
            } else {
                $row->setValue($kept[$locale] = $changes[$locale]);
            }
            unset($changes[$locale]);
        }
        foreach (array_filter($changes, 'is_string') as $locale => $value) {
            $this->entityManager->persist(new SiteContent($key, $locale, $value));
            $kept[$locale] = $value;
        }
        $this->entityManager->flush();

        return $kept;
    }

    private function refuse(string $message): JsonResponse
    {
        return new JsonResponse(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
