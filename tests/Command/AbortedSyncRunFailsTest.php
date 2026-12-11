<?php

namespace App\Tests\Command;

use App\Command\RematchCommand;
use App\Command\SyncNavidromeCommand;
use App\Docker\NavidromeContainerManager;
use App\Entity\RunHistory;
use App\Navidrome\NavidromeSyncReport;
use App\Navidrome\NavidromeSyncService;
use App\Service\RunHistoryRecorder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * #335: a run stopped by consecutive API errors left the queue pending but
 * was logged « terminé avec succès », which hid a stalled queue for nine days.
 */
class AbortedSyncRunFailsTest extends TestCase
{
    public function testReportExplainsAnAbortedRunOnly(): void
    {
        $report = new NavidromeSyncReport();
        $this->assertNull($report->failureMessage());

        $report->considered = 211;
        $report->apiErrors = 25;
        $report->abortedOnApiErrors = true;
        $this->assertStringContainsString('25 erreur(s)', (string) $report->failureMessage());
    }

    /**
     * @return iterable<string, array{0: class-string<RematchCommand|SyncNavidromeCommand>, 1: string}>
     */
    public static function commands(): iterable
    {
        yield 'sync-navidrome' => [SyncNavidromeCommand::class, 'app:scrobbles:sync-navidrome'];
        yield 'rematch' => [RematchCommand::class, 'app:scrobbles:rematch'];
    }

    /**
     * @param class-string<RematchCommand|SyncNavidromeCommand> $class
     */
    #[DataProvider('commands')]
    public function testAbortedRunExitsInFailureAndRecordsTheFailure(string $class, string $name): void
    {
        [$tester, $failures] = $this->runCommand($class, $name, aborted: true);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Run interrompu', $tester->getDisplay());
        $this->assertCount(1, $failures);
        $this->assertNotNull($failures[0]);
    }

    /**
     * @param class-string<RematchCommand|SyncNavidromeCommand> $class
     */
    #[DataProvider('commands')]
    public function testCompleteRunStillSucceeds(string $class, string $name): void
    {
        [$tester, $failures] = $this->runCommand($class, $name, aborted: false);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame([null], $failures);
    }

    /**
     * @param class-string<RematchCommand|SyncNavidromeCommand> $class
     *
     * @return array{0: CommandTester, 1: list<?string>}
     */
    private function runCommand(string $class, string $name, bool $aborted): array
    {
        $report = new NavidromeSyncReport();
        $report->considered = 30;
        $report->apiErrors = $aborted ? 25 : 0;
        $report->abortedOnApiErrors = $aborted;

        $service = $this->createMock(NavidromeSyncService::class);
        $service->method('process')->willReturn($report);

        $failures = [];
        $recorder = $this->createMock(RunHistoryRecorder::class);
        $recorder->method('record')->willReturnCallback(
            static function (string $type, string $ref, string $label, callable $action, ?callable $metrics = null, ?callable $failure = null) use (&$failures) {
                $result = $action(new RunHistory($type, $ref, $label));
                $failures[] = $failure !== null ? $failure($result) : 'no extractFailure';

                return $result;
            },
        );

        $app = new Application();
        $container = $this->createMock(NavidromeContainerManager::class);
        $app->add($class === RematchCommand::class
            ? new RematchCommand($service, $recorder, $container)
            : new SyncNavidromeCommand($service, $recorder, $container));
        $tester = new CommandTester($app->find($name));
        $tester->execute(['--force' => true]);

        return [$tester, $failures];
    }
}
