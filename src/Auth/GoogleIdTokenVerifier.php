<?php

namespace App\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Vérifie un jeton d'identité Google : signature, émetteur, destinataire, expiration, e-mail vérifié. */
final class GoogleIdTokenVerifier
{
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';
    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly CacheInterface $cache,
        #[Autowire('%env(GOOGLE_CLIENT_ID)%')]
        private readonly string $clientId,
    ) {
    }

    public function isConfigured(): bool
    {
        return '' !== $this->clientId;
    }

    /**
     * @return string l'adresse e-mail vérifiée par Google, en minuscules
     *
     * @throws InvalidGoogleToken
     * @throws GoogleKeysUnavailable
     */
    public function verify(string $idToken): string
    {
        if (!$this->isConfigured() || '' === $idToken) {
            throw new InvalidGoogleToken();
        }

        try {
            $jwks = $this->cache->get('google_jwks', function (ItemInterface $item): array {
                $item->expiresAfter(3600);

                return $this->http->request('GET', self::JWKS_URL, ['timeout' => 5])->toArray();
            });
            $keys = JWK::parseKeySet($jwks, 'RS256');
        } catch (\Throwable $e) {
            throw new GoogleKeysUnavailable($e->getMessage(), 0, $e);
        }

        try {
            JWT::$leeway = 30;
            $claims = (array) JWT::decode($idToken, $keys);
        } catch (\Throwable $e) {
            throw new InvalidGoogleToken('', 0, $e);
        }

        $email = $claims['email'] ?? null;
        if (
            !\in_array($claims['iss'] ?? null, self::ISSUERS, true)
            || ($claims['aud'] ?? null) !== $this->clientId
            || !\is_string($email) || '' === $email
            || true !== ($claims['email_verified'] ?? false)
        ) {
            throw new InvalidGoogleToken();
        }

        return mb_strtolower($email);
    }
}
