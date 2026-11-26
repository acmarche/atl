<?php

namespace App\Tests\Command;

use AcMarche\Mercredi\Entity\Enfant;
use AcMarche\Mercredi\Entity\Facture\Facture;
use AcMarche\Mercredi\Entity\Facture\FacturePresence;
use AcMarche\Mercredi\Entity\Jour;
use AcMarche\Mercredi\Entity\Presence\Accueil;
use AcMarche\Mercredi\Entity\Presence\Presence;
use AcMarche\Mercredi\Entity\Scolaire\Ecole;
use AcMarche\Mercredi\Entity\Tuteur;
use AcMarche\Mercredi\Facture\FactureInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class FactureComplementaireCommandTest extends KernelTestCase
{
    private const string MONTH = '10-2099';

    private EntityManagerInterface $em;
    private ?string $previousDatabaseUrl = null;
    private Ecole $libreHotton;
    private Ecole $autreEcole;
    private Tuteur $tuteur;
    private Facture $factureExistante;

    protected function setUp(): void
    {
        $this->previousDatabaseUrl = $_SERVER['DATABASE_URL'] ?? null;
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';

        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConfiguration()->setUseSchemaEditorApi(true);
        new SchemaTool($this->em)->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->libreHotton = $this->createEcole('Ecole libre Hotton', 'LH');
        $this->autreEcole = $this->createEcole('Ecole communale', 'COMHOT');

        $this->tuteur = new Tuteur();
        $this->tuteur->setNom('Dupont');
        $this->tuteur->setPrenom('Marie');
        $this->tuteur->setUserAdd('test');
        $this->em->persist($this->tuteur);

        $lea = $this->createEnfant('Léa', $this->libreHotton);
        $tom = $this->createEnfant('Tom', $this->autreEcole);

        // Accueil déjà facturé lors de la génération initiale du mois
        $accueilFacture = $this->createAccueil($lea, '2099-10-02');
        $this->factureExistante = new Facture($this->tuteur);
        $this->factureExistante->setNom('Dupont');
        $this->factureExistante->setMois(self::MONTH);
        $this->factureExistante->setFactureLe(new \DateTime());
        $this->factureExistante->setUserAdd('test');
        $this->em->persist($this->factureExistante);
        $this->em->flush();
        $ligne = new FacturePresence($this->factureExistante, $lea->getId(), $accueilFacture->getId(), FactureInterface::OBJECT_ACCUEIL);
        $ligne->setPresenceDate($accueilFacture->getDateJour());
        $ligne->setNom('Dupont');
        $ligne->setPrenom('Léa');
        $ligne->setCoutBrut(0.5);
        $ligne->setCoutCalculated(0.5);
        $this->em->persist($ligne);

        // Encodés après coup
        $this->createAccueil($lea, '2099-10-09');
        $this->createPresence($lea, '2099-10-15');
        $this->createAccueil($tom, '2099-10-09');
        // Autre mois : jamais repris
        $this->createAccueil($lea, '2099-11-06');

        $this->em->flush();
        $this->em->clear();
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

    public function testSimulationCreatesNothing(): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::SUCCESS, $tester->execute(['mois' => self::MONTH, '--ecole' => [$this->libreHotton->getId()]]));
        self::assertStringContainsString('seraient créées', $tester->getDisplay());
        self::assertCount(1, $this->em->getRepository(Facture::class)->findAll());
    }

    public function testBillsOnlyUnbilledItemsOfTheSelectedSchool(): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::SUCCESS, $tester->execute([
            'mois' => self::MONTH,
            '--ecole' => [$this->libreHotton->getId()],
            '--force' => true,
        ]));

        $factures = $this->em->getRepository(Facture::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $factures);

        // La facture d'origine n'a pas bougé
        self::assertSame($this->factureExistante->getId(), $factures[0]->getId());
        self::assertCount(1, $factures[0]->getFacturePresences());

        $complementaire = $factures[1];
        self::assertGreaterThan($this->factureExistante->getId(), $complementaire->getId());
        self::assertSame(self::MONTH, $complementaire->getMois());
        self::assertNotEmpty($complementaire->getCommunication());

        $lignes = $complementaire->getFacturePresences()->toArray();
        self::assertCount(2, $lignes, "L'accueil et la présence non facturés de Léa, pas ceux de Tom ni de novembre");
        foreach ($lignes as $ligne) {
            self::assertSame('Léa', $ligne->getPrenom());
            self::assertSame('2099-10', $ligne->getPresenceDate()->format('Y-m'));
        }

        // Relancer ne refacture rien
        self::assertSame(Command::SUCCESS, $tester->execute([
            'mois' => self::MONTH,
            '--ecole' => [$this->libreHotton->getId()],
            '--force' => true,
        ]));
        self::assertStringContainsString('Aucune présence', $tester->getDisplay());
        self::assertCount(2, $this->em->getRepository(Facture::class)->findAll());
    }

    public function testWithoutSchoolBillsEveryUnbilledItem(): void
    {
        self::assertSame(Command::SUCCESS, $this->createTester()->execute(['mois' => self::MONTH, '--force' => true]));

        $factures = $this->em->getRepository(Facture::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $factures);
        self::assertCount(3, $factures[1]->getFacturePresences());
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['2026-10'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['13-2026'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['1-2026'])]
    public function testRejectsInvalidMonth(string $mois): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::INVALID, $tester->execute(['mois' => $mois]));
        self::assertStringContainsString('Mois invalide', $tester->getDisplay());
    }

    public function testRejectsUnknownSchool(): void
    {
        $tester = $this->createTester();

        self::assertSame(Command::INVALID, $tester->execute(['mois' => self::MONTH, '--ecole' => ['999']]));
        self::assertStringContainsString('1 = Ecole libre', $tester->getDisplay());
    }

    private function createTester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('mercredi:facture-complementaire'));
    }

    private function createEcole(string $nom, string $abreviation): Ecole
    {
        $ecole = new Ecole();
        $ecole->setNom($nom);
        $ecole->setAbreviation($abreviation);
        $this->em->persist($ecole);

        return $ecole;
    }

    private function createEnfant(string $prenom, Ecole $ecole): Enfant
    {
        $enfant = new Enfant();
        $enfant->setNom('Dupont');
        $enfant->setPrenom($prenom);
        $enfant->setEcole($ecole);
        $enfant->setUserAdd('test');
        $this->em->persist($enfant);

        return $enfant;
    }

    private function createAccueil(Enfant $enfant, string $date): Accueil
    {
        $accueil = new Accueil($this->tuteur, $enfant);
        $accueil->setDateJour(new \DateTime($date));
        $accueil->setHeure('Matin');
        $accueil->setDuree(1);
        $accueil->setUserAdd('test');
        $this->em->persist($accueil);
        $this->em->flush();

        return $accueil;
    }

    private function createPresence(Enfant $enfant, string $date): Presence
    {
        $jour = new Jour(new \DateTime($date));
        $this->em->persist($jour);

        $presence = new Presence($this->tuteur, $enfant, $jour);
        $presence->setUserAdd('test');
        $this->em->persist($presence);

        return $presence;
    }
}
