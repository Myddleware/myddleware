<?php

namespace App\Tests\Command;

use App\Command\UpgradeCommand;
use App\Manager\JobManager;
use App\Manager\UpgradeManager;
use App\Service\DebugLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Exit code of the command myddleware:upgrade: 0 only when every step of the upgrade is successful.
 */
class UpgradeCommandTest extends TestCase
{
    private const STEPS = ['beforeUpdate', 'setConfigParam', 'updateFiles', 'updateVendors', 'updateDatabase', 'clearSymfonyCache', 'yarnAction', 'afterUpdate'];

    public function testSuccess(): void
    {
        $this->assertSame(Command::SUCCESS, $this->runCommand($this->jobManager(true)));
    }

    public function testFailedUpgrade(): void
    {
        $this->assertSame(Command::FAILURE, $this->runCommand($this->jobManager(false)));
    }

    public function testExceptionClosesTheJob(): void
    {
        $jobManager = $this->jobManager(null);
        $jobManager->method('upgrade')->willThrowException(new \Exception('failure'));
        $jobManager->expects($this->once())->method('closeJob');

        $this->assertSame(Command::FAILURE, $this->runCommand($jobManager));
    }

    public function testJobNotStarted(): void
    {
        $jobManager = $this->createMock(JobManager::class);
        $jobManager->method('initJob')->willReturn(['success' => false, 'message' => 'another task running']);
        $jobManager->expects($this->never())->method('upgrade');

        $this->assertSame(Command::FAILURE, $this->runCommand($jobManager));
    }

    /**
     * @dataProvider failingSteps
     */
    public function testManagerResult(?string $failingStep): void
    {
        $_ENV['MYDDLEWARE_VERSION'] ??= 'test';
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->method('getEnvironment')->willReturn('test');
        $kernel->method('getProjectDir')->willReturn(sys_get_temp_dir());
        $manager = $this->getMockBuilder(UpgradeManager::class)
            ->setConstructorArgs([new NullLogger(), $kernel, $this->createMock(EntityManagerInterface::class), $this->createMock(DebugLogger::class)])
            ->onlyMethods(self::STEPS)
            ->getMock();
        if (null !== $failingStep) {
            $manager->method($failingStep)->willThrowException(new \Exception('failure of the step'));
        }

        $output = new BufferedOutput();
        $manager->processUpgrade($output);

        $this->assertSame(null === $failingStep, $manager->isSuccessful());
        $this->assertStringContainsString(null === $failingStep ? 'successfully updated' : 'failure of the step', $output->fetch());
    }

    public static function failingSteps(): iterable
    {
        yield 'no failure' => [null];
        foreach (self::STEPS as $step) {
            yield $step => [$step];
        }
    }

    private function jobManager(?bool $result): JobManager
    {
        $jobManager = $this->createMock(JobManager::class);
        $jobManager->method('initJob')->willReturn(['success' => true]);
        $jobManager->method('getId')->willReturn('job_id');
        if (null !== $result) {
            $jobManager->method('upgrade')->willReturn($result);
        }

        return $jobManager;
    }

    private function runCommand(JobManager $jobManager): int
    {
        return (new CommandTester(new UpgradeCommand(new NullLogger(), $jobManager)))->execute([]);
    }
}
