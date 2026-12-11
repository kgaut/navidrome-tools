<?php

namespace App\Command;

use App\Docker\NavidromeContainerException;
use App\Docker\NavidromeContainerManager;
use App\Entity\RunHistory;
use App\Entity\ScrobbleSync;
use App\Navidrome\NavidromeSyncReport;
use App\Navidrome\NavidromeSyncService;
use App\Service\RunHistoryRecorder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Re-attempt matching for the scrobbles left PENDING of a given target.
 *
 * Ne (re-)remet PLUS les non-matchés en attente : c'est désormais le rôle de
 * `app:scrobbles:requeue-unmatched` (reset unmatched → pending + purge des
 * négatifs du cache). Cette commande ne fait que RE-JOUER la cascade sur les
 * lignes déjà en attente — non destructive, relançable sans risque.
 *
 * Flux type : `app:scrobbles:requeue-unmatched` (une fois, après avoir ajouté
 * des morceaux / créé des alias / déployé un matcher amélioré) puis `rematch`
 * (autant de fois que nécessaire, éventuellement par lots via --limit).
 *
 * Affiche l'avancement (compteurs) tous les 50 scrobbles ; en mode verbeux
 * (-v), liste en plus chaque match résolu (✓ matched / ≈ doublon + stratégie).
 */
#[AsCommand(
    name: 'app:scrobbles:rematch',
    description: 'Re-attempt matching for unmatched scrobbles (navidrome).',
)]
class RematchCommand extends Command
{
    public function __construct(
        private readonly NavidromeSyncService $navidromeSync,
        private readonly RunHistoryRecorder $recorder,
        private readonly NavidromeContainerManager $container,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('target', 't', InputOption::VALUE_REQUIRED, 'Target: navidrome (the only one since #313).', 'navidrome')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Match pending rows without writing.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max rows to process (0 = no limit).', '0')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Bypass Navidrome container pre-flight.')
            ->addOption('auto-stop', null, InputOption::VALUE_NONE, 'Auto-stop Navidrome (only relevant for navidrome target).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $target = (string) $input->getOption('target');
        $dryRun = (bool) $input->getOption('dry-run');
        $limit = max(0, (int) $input->getOption('limit'));
        $force = (bool) $input->getOption('force');
        $autoStop = (bool) $input->getOption('auto-stop');

        if ($target !== ScrobbleSync::TARGET_NAVIDROME) {
            $io->error(sprintf('Invalid target "%s". Use "navidrome".', $target));
            return Command::FAILURE;
        }

        if (!$dryRun && !$autoStop) {
            try {
                $this->container->assertSafeToWrite($force);
            } catch (NavidromeContainerException $e) {
                $io->error($e->getMessage());
                return Command::FAILURE;
            }
        }

        $label = sprintf('%s rematch%s', $target, $dryRun ? ' [dry-run]' : '');
        $type = RunHistory::TYPE_NAVIDROME_REMATCH;

        // Avancement (compteurs) affiché tous les 50 scrobbles — toujours visible.
        $progress = function (int $c, int $m, int $d, int $u) use ($io): void {
            $io->writeln(sprintf('  considered=%d matched=%d duplicates=%d unmatched=%d', $c, $m, $d, $u));
        };
        // Détail des matchs résolus au fil de l'eau — visible seulement en mode
        // verbeux (-v) pour ne pas noyer les logs cron lors des gros rematch.
        $onMatch = function (ScrobbleSync $sync, string $status, ?string $strategy) use ($io): void {
            $scrobble = $sync->getScrobble();
            $io->writeln(sprintf(
                '  %s %s — %s%s',
                $status === ScrobbleSync::STATUS_DUPLICATE ? '≈' : '✓',
                $scrobble->getArtist(),
                $scrobble->getTitle(),
                $strategy !== null ? sprintf('  [%s]', $strategy) : '',
            ), OutputInterface::VERBOSITY_VERBOSE);
        };

        try {
            $runProcess = fn () => $this->recorder->record(
                type: $type,
                reference: 'unmatched',
                label: $label,
                action: function (RunHistory $entry) use ($limit, $dryRun, $progress, $onMatch): NavidromeSyncReport {
                    // Ne reset PLUS les non-matchés ni ne purge le cache : on
                    // ne fait que ré-jouer la cascade sur les lignes déjà en
                    // attente. Pour re-queuer les non-matchés,
                    // `app:scrobbles:requeue-unmatched`.
                    return $this->navidromeSync->process(limit: $limit, dryRun: $dryRun, run: $entry, progress: $progress, onMatch: $onMatch);
                },
                extractFailure: static fn (NavidromeSyncReport $r): ?string => $r->failureMessage(),
                extractMetrics: static fn (NavidromeSyncReport $r): array => [
                    'considered' => $r->considered,
                    'matched' => $r->matched,
                    'duplicates' => $r->duplicates,
                    'unmatched' => $r->unmatched,
                    'api_errors' => $r->apiErrors,
                ],
            );

            $report = ($autoStop && !$dryRun)
                ? $this->container->runWithNavidromeStopped($runProcess)
                : $runProcess();
        } catch (\Throwable $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Navidrome rematch done. matched=%d unmatched=%d',
            $report->matched,
            $report->unmatched,
        ));

        $failure = $report->failureMessage();
        if ($failure !== null) {
            // Exit non-zero so the cron script notifies (#335).
            $io->error($failure);

            return Command::FAILURE;
        }

        if ($report->apiErrors > 0) {
            $io->warning(sprintf(
                '%d scrobble(s) ignoré(s) sur erreur API Last.fm (laissés en pending, relancez pour réessayer).',
                $report->apiErrors,
            ));
        }

        return Command::SUCCESS;
    }
}
