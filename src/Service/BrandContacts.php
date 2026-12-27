<?php

namespace App\Service;

use App\Entity\SiteContent;
use Doctrine\ORM\EntityManagerInterface;

/** Coordonnées affichées dans les e-mails : celles saisies sur le site, sinon celles d'origine. */
final class BrandContacts
{
    private const DEFAULTS = [
        'contact.phone' => '+261 32 64 782 91',
        'contact.email' => 'info@madabooking.mg',
        'contact.whatsapp' => '+261 32 64 782 91',
        'contact.address' => 'Boulevard Joffre, Mahajanga 401, Madagascar',
    ];

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** @return array{phone: string, phoneLink: string, email: string, address: string, whatsappUrl: string} */
    public function all(): array
    {
        $values = self::DEFAULTS;
        try {
            $rows = $this->entityManager->getRepository(SiteContent::class)->findBy(['key' => array_keys($values), 'locale' => '*']);
            foreach ($rows as $row) {
                $values[$row->getKey()] = $row->getValue();
            }
        } catch (\Throwable) {
            // Un e-mail doit partir même si la table n'est pas encore là
        }

        return [
            'phone' => $values['contact.phone'],
            'phoneLink' => preg_replace('/\(0\)|[^\d+]/', '', $values['contact.phone']),
            'email' => $values['contact.email'],
            'address' => $values['contact.address'],
            'whatsappUrl' => 'https://wa.me/'.preg_replace('/\D/', '', $values['contact.whatsapp']),
        ];
    }
}
