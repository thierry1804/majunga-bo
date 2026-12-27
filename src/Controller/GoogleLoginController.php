<?php

namespace App\Controller;

use App\Auth\GoogleIdTokenVerifier;
use App\Auth\GoogleKeysUnavailable;
use App\Auth\InvalidGoogleToken;
use App\Repository\UserRepository;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/** Connexion avec Google, réservée aux utilisateurs déjà enregistrés : aucun compte n'est créé. */
final class GoogleLoginController
{
    public function __construct(
        private readonly GoogleIdTokenVerifier $verifier,
        private readonly UserRepository $users,
        private readonly JWTTokenManagerInterface $jwtManager,
        #[Autowire(service: 'limiter.login')]
        private readonly RateLimiterFactory $limiter,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/api/login/google', name: 'api_login_google', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->verifier->isConfigured()) {
            return $this->refuse('La connexion Google n\'est pas configurée.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        if (!$this->limiter->create('google_'.$request->getClientIp())->consume()->isAccepted()) {
            return $this->refuse('Trop de tentatives de connexion. Patientez une minute.', Response::HTTP_TOO_MANY_REQUESTS);
        }

        $data = json_decode($request->getContent(), true);
        $credential = \is_array($data) && \is_string($data['credential'] ?? null) ? $data['credential'] : '';

        try {
            $email = $this->verifier->verify($credential);
        } catch (InvalidGoogleToken) {
            return $this->refuse('Connexion Google refusée.', Response::HTTP_UNAUTHORIZED);
        } catch (GoogleKeysUnavailable $e) {
            $this->logger->error('Connexion Google : clés de Google illisibles.', ['exception' => $e]);

            return $this->refuse('La connexion Google est momentanément indisponible.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $user = $this->users->findOneByEmailIgnoringCase($email);
        if (null === $user) {
            return $this->refuse('Aucun compte n\'est associé à cette adresse Google.', Response::HTTP_UNAUTHORIZED);
        }

        return new JsonResponse(['token' => $this->jwtManager->create($user)]);
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message], $status);
    }
}
