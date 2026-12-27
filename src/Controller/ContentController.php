<?php

namespace App\Controller;

use App\Content\ContentKeys;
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

    /** Remplace tout ce qui est personnalisé pour cette clé : une langue absente revient à l'origine. */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/content/{key}', name: 'save', methods: ['PUT'])]
    public function save(string $key, Request $request): JsonResponse
    {
        $values = json_decode($request->getContent(), true)['values'] ?? null;
        if (!ContentKeys::exists($key) || !\is_array($values)) {
            return $this->refuse('Contenu non reconnu.');
        }

        $kept = [];
        foreach ($values as $locale => $value) {
            if (!\is_string($value)) {
                return $this->refuse('Valeur invalide.');
            }
            $value = trim($value);
            if ('' === $value) {
                continue;
            }
            if ($error = ContentKeys::check($key, (string) $locale, $value)) {
                return $this->refuse($error);
            }
            $kept[$locale] = $value;
        }

        $this->replace($key, $kept);

        return new JsonResponse(['key' => $key, 'values' => (object) $kept]);
    }

    #[IsGranted('ROLE_EDITOR')]
    #[Route('/content/{key}', name: 'reset', methods: ['DELETE'])]
    public function reset(string $key): Response
    {
        $this->replace($key, []);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /** @param array<string, string> $values par langue */
    private function replace(string $key, array $values): void
    {
        foreach ($this->entityManager->getRepository(SiteContent::class)->findBy(['key' => $key]) as $row) {
            if (isset($values[$row->getLocale()])) {
                $row->setValue($values[$row->getLocale()]);
                unset($values[$row->getLocale()]);
            } else {
                $this->entityManager->remove($row);
            }
        }
        foreach ($values as $locale => $value) {
            $this->entityManager->persist(new SiteContent($key, $locale, $value));
        }
        $this->entityManager->flush();
    }

    private function refuse(string $message): JsonResponse
    {
        return new JsonResponse(['message' => $message], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
