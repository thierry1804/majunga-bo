<?php

namespace App\Controller;

use App\Entity\SiteContent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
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
     * Les écrans d'avant le brouillon mettaient leurs textes en ligne directement.
     * Ils sont invités à recharger : voir `LayoutController`.
     */
    #[IsGranted('ROLE_EDITOR')]
    #[Route('/content/{key}', name: 'save', methods: ['PUT', 'DELETE'])]
    public function outdated(): JsonResponse
    {
        return new JsonResponse(['message' => 'Le site a été mis à jour. Rechargez la page avant de continuer.'], Response::HTTP_CONFLICT);
    }
}
