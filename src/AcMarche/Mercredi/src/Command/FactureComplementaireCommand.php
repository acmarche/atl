<?php

namespace AcMarche\Mercredi\Command;

use AcMarche\Mercredi\Contrat\Facture\FactureCalculatorInterface;
use AcMarche\Mercredi\Contrat\Facture\FactureHandlerInterface;
use AcMarche\Mercredi\Ecole\Repository\EcoleRepository;
use AcMarche\Mercredi\Entity\Presence\Accueil;
use AcMarche\Mercredi\Entity\Presence\Presence;
use AcMarche\Mercredi\Entity\Scolaire\Ecole;
use AcMarche\Mercredi\Facture\Repository\FacturePresenceNonPayeRepository;
use AcMarche\Mercredi\Tuteur\Repository\TuteurRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/**
 * Factures complémentaires : facture, pour un mois déjà facturé, les présences et accueils
 * encodés après la génération. Les factures existantes ne sont pas modifiées, les nouvelles
 * reçoivent les numéros suivants.
 */
#[AsCommand(
    name: 'mercredi:facture-complementaire',
    description: 'Génère des factures complémentaires pour les présences/accueils d\'un mois encore non facturés'
)]
class FactureComplementaireCommand extends Command
{
    public function __construct(
        private readonly TuteurRepository $tuteurRepository,
        private readonly EcoleRepository $ecoleRepository,
        private readonly FacturePresenceNonPayeRepository $facturePresenceNonPayeRepository,
        private readonly FactureHandlerInterface $factureHandler,
        private readonly FactureCalculatorInterface $factureCalculator,
        private readonly LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('mois', InputArgument::REQUIRED, 'Mois au format MM-AAAA (ex. 10-2026)')
            ->addOption('ecole', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Id de l\'école dont les enfants sont à facturer (répétable). Par défaut : toutes les écoles')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Crée réellement les factures (sans cette option : simulation)')
            ->setHelp(<<<'HELP'
                Ne reprend que les présences et accueils du mois qui ne figurent sur aucune facture :
                les factures déjà générées restent inchangées.

                  <info>php bin/console mercredi:facture-complementaire 10-2026 --ecole=5</info>          simulation
                  <info>php bin/console mercredi:facture-complementaire 10-2026 --ecole=5 --force</info>  création
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $mois = (string) $input->getArgument('mois');
        $date = \DateTimeImmutable::createFromFormat('!m-Y', $mois);
        if (false === $date || $date->format('m-Y') !== $mois) {
            $io->error(\sprintf('Mois invalide « %s », format attendu MM-AAAA (ex. 10-2026).', $mois));

            return Command::INVALID;
        }

        $ecoles = [];
        foreach ($input->getOption('ecole') as $ecoleId) {
            $ecole = $this->ecoleRepository->find((int) $ecoleId);
            if (!$ecole instanceof Ecole) {
                $io->error(\sprintf('École %s introuvable. Écoles : %s', $ecoleId, $this->listEcoles()));

                return Command::INVALID;
            }
            $ecoles[$ecole->getId()] = $ecole;
        }

        $force = (bool) $input->getOption('force');

        $lock = $this->lockFactory->createLock('mercredi-facture-generate');
        if (!$lock->acquire()) {
            $io->warning('Une génération de factures est déjà en cours.');

            return Command::FAILURE;
        }

        try {
            return $this->generate($io, $mois, $date, $ecoles, $force);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<int, Ecole> $ecoles
     */
    private function generate(SymfonyStyle $io, string $mois, \DateTimeImmutable $date, array $ecoles, bool $force): int
    {
        $io->title(\sprintf(
            'Factures complémentaires %s — %s%s',
            $mois,
            [] === $ecoles ? 'toutes les écoles' : implode(', ', array_map(strval(...), $ecoles)),
            $force ? '' : ' (simulation)',
        ));

        $rows = [];
        $factureIds = [];
        $grandTotal = 0.0;

        foreach ($this->tuteurRepository->findAllOrderByNom() as $tuteur) {
            $presences = $this->filterByEcole(
                $this->facturePresenceNonPayeRepository->findPresencesNonPayes($tuteur, $date),
                $ecoles,
            );
            $accueils = $this->filterByEcole(
                $this->facturePresenceNonPayeRepository->findAccueilsNonPayes($tuteur, $date),
                $ecoles,
            );

            if ([] === $presences && [] === $accueils) {
                continue;
            }

            $enfants = [];
            foreach ([...$presences, ...$accueils] as $item) {
                $enfants[$item->getEnfant()->getId()] = $item->getEnfant()->getPrenom().' '.$item->getEnfant()->getNom();
            }

            $numero = '-';
            $total = '-';
            if ($force) {
                $facture = $this->factureHandler->newFacture($tuteur);
                $facture->setMois($mois);
                $facture = $this->factureHandler->handleManually(
                    $facture,
                    array_map(static fn (Presence $presence): int => $presence->getId(), $presences),
                    array_map(static fn (Accueil $accueil): int => $accueil->getId(), $accueils),
                );
                $montant = $this->factureCalculator->createDetail($facture)->total;
                $grandTotal += $montant;
                $factureIds[] = $facture->getId();
                $numero = (string) $facture->getId();
                $total = number_format($montant, 2, ',', '.').' €';
            }

            $rows[] = [$numero, (string) $tuteur, implode(', ', $enfants), \count($presences), \count($accueils), $total];
        }

        if ([] === $rows) {
            $io->success('Aucune présence ni aucun accueil non facturé pour ce mois.');

            return Command::SUCCESS;
        }

        $io->table(['Facture', 'Tuteur', 'Enfants', 'Présences', 'Accueils', 'Montant'], $rows);

        if (!$force) {
            $io->note(\sprintf('%d facture(s) seraient créées. Relancez avec --force pour les générer.', \count($rows)));

            return Command::SUCCESS;
        }

        $io->success(\sprintf(
            '%d facture(s) complémentaire(s) créée(s) : n° %d à %d, total %s €. Elles peuvent être envoyées depuis l\'interface comme les autres factures du mois.',
            \count($factureIds),
            min($factureIds),
            max($factureIds),
            number_format($grandTotal, 2, ',', '.'),
        ));

        return Command::SUCCESS;
    }

    /**
     * @template T of Presence|Accueil
     *
     * @param T[]               $items
     * @param array<int, Ecole> $ecoles
     *
     * @return T[]
     */
    private function filterByEcole(array $items, array $ecoles): array
    {
        if ([] === $ecoles) {
            return $items;
        }

        return array_values(array_filter(
            $items,
            static fn (Presence|Accueil $item): bool => null !== ($ecoleId = $item->getEnfant()->getEcole()?->getId())
                && isset($ecoles[$ecoleId]),
        ));
    }

    private function listEcoles(): string
    {
        return implode(', ', array_map(
            static fn (Ecole $ecole): string => $ecole->getId().' = '.$ecole->getNom(),
            $this->ecoleRepository->findAllOrderByNom(),
        ));
    }
}
