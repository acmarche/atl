<?php

namespace App\Tests\Facture;

use AcMarche\Mercredi\Entity\Facture\Facture;
use AcMarche\Mercredi\Entity\Tuteur;
use AcMarche\Mercredi\Facture\Repository\FactureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FactureRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ?string $previousDatabaseUrl = null;

    protected function setUp(): void
    {
        $this->previousDatabaseUrl = $_SERVER['DATABASE_URL'] ?? null;
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';

        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConfiguration()->setUseSchemaEditorApi(true);
        new SchemaTool($this->em)->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        if (null === $this->previousDatabaseUrl) {
            unset($_SERVER['DATABASE_URL'], $_ENV['DATABASE_URL']);
        } else {
            $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $this->previousDatabaseUrl;
        }
        parent::tearDown();
    }

    public function testFindByTuteurSortsByFactureLeThenNumberMostRecentFirst(): void
    {
        $tuteur = new Tuteur();
        $tuteur->setNom('Dupont');
        $tuteur->setUserAdd('test');
        $this->em->persist($tuteur);

        // Créées dans le désordre ; deux factures le même jour départagées par le numéro
        $septembre = $this->createFacture($tuteur, '2026-10-15', '09-2026');
        $octobre = $this->createFacture($tuteur, '2026-11-17', '10-2026');
        $complement = $this->createFacture($tuteur, '2026-11-17', '10-2026');
        $aout = $this->createFacture($tuteur, '2026-09-14', '08-2026');
        $this->em->flush();
        $this->em->clear();

        $tuteur = $this->em->find(Tuteur::class, $tuteur->getId());
        $ids = array_map(
            static fn (Facture $facture): int => $facture->getId(),
            self::getContainer()->get(FactureRepository::class)->findByTuteur($tuteur),
        );

        self::assertSame([$complement->getId(), $octobre->getId(), $septembre->getId(), $aout->getId()], $ids);
    }

    private function createFacture(Tuteur $tuteur, string $factureLe, string $mois): Facture
    {
        $facture = new Facture($tuteur);
        $facture->setNom('Dupont');
        $facture->setMois($mois);
        $facture->setFactureLe(new \DateTime($factureLe));
        $facture->setUserAdd('test');
        $this->em->persist($facture);

        return $facture;
    }
}
