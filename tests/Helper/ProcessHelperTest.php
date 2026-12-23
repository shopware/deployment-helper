<?php

declare(strict_types=1);

namespace Shopware\Deployment\Tests\Helper;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Deployment\Helper\ProcessHelper;
use Shopware\Deployment\Tests\TestUtil\BufferedConsoleOutput;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

#[CoversClass(ProcessHelper::class)]
class ProcessHelperTest extends TestCase
{
    public function testGetPluginListUsesFormatJson(): void
    {
        $projectDir = $this->makeFakeProjectDir(<<<'PHP'
            if (array_slice($argv, 1) !== ['plugin:list', '--format', 'json']) {
                fwrite(STDERR, "unexpected arguments\n");
                exit(1);
            }
            echo '[{"name":"modern"}]';
            PHP);

        try {
            $helper = new ProcessHelper($projectDir);

            static::assertSame('[{"name":"modern"}]', $helper->getPluginList());
        } finally {
            $this->removeDirectory($projectDir);
        }
    }

    public function testGetPluginListFallsBackWhenFormatIsNotAvailable(): void
    {
        $projectDir = $this->makeFakeProjectDir(<<<'PHP'
            if (array_slice($argv, 1) === ['plugin:list', '--format', 'json']) {
                file_put_contents(__DIR__ . '/../format-attempted', '');
                fwrite(STDERR, 'The "--format" option does not exist.');
                exit(1);
            }
            if (array_slice($argv, 1) !== ['plugin:list', '--json'] || !file_exists(__DIR__ . '/../format-attempted')) {
                fwrite(STDERR, "unexpected arguments\n");
                exit(1);
            }
            echo '[{"name":"legacy"}]';
            PHP);

        try {
            $helper = new ProcessHelper($projectDir);

            static::assertSame('[{"name":"legacy"}]', $helper->getPluginList());
        } finally {
            $this->removeDirectory($projectDir);
        }
    }

    public function testGetPluginListPreservesUnrelatedFailure(): void
    {
        $projectDir = $this->makeFakeProjectDir(<<<'PHP'
            if (in_array('--json', $argv, true)) {
                echo 'unexpected fallback';
                exit(0);
            }
            fwrite(STDERR, 'database unavailable');
            exit(7);
            PHP);

        try {
            $helper = new ProcessHelper($projectDir);

            try {
                $helper->getPluginList();
                static::fail('expected ProcessFailedException');
            } catch (ProcessFailedException $e) {
                static::assertSame(7, $e->getProcess()->getExitCode());
                static::assertSame('database unavailable', $e->getProcess()->getErrorOutput());
                static::assertStringContainsString("'--format' 'json'", $e->getProcess()->getCommandLine());
            }
        } finally {
            $this->removeDirectory($projectDir);
        }
    }

    public function testGetPluginListPreservesFallbackFailure(): void
    {
        $projectDir = $this->makeFakeProjectDir(<<<'PHP'
            if (in_array('--format', $argv, true)) {
                fwrite(STDERR, 'The "--format" option does not exist.');
                exit(1);
            }
            fwrite(STDERR, 'legacy command failed');
            exit(9);
            PHP);

        try {
            $helper = new ProcessHelper($projectDir);

            try {
                $helper->getPluginList();
                static::fail('expected ProcessFailedException');
            } catch (ProcessFailedException $e) {
                static::assertSame(9, $e->getProcess()->getExitCode());
                static::assertSame('legacy command failed', $e->getProcess()->getErrorOutput());
                static::assertStringContainsString("'--json'", $e->getProcess()->getCommandLine());
            }
        } finally {
            $this->removeDirectory($projectDir);
        }
    }

    public function testOutputIsBuffered(): void
    {
        $output = new BufferedConsoleOutput();
        $helper = new ProcessHelper('/tmp', output: $output);

        $helper->runAndTail('echo "test"');

        static::assertStringContainsString('Start: echo "test"', $output->getStdout());
        static::assertStringContainsString('test', $output->getStdout());
        static::assertStringContainsString('End: echo "test"', $output->getStdout());
    }

    public function testFailedCommandPrintsFailedStatusAndTime(): void
    {
        $output = new BufferedConsoleOutput();
        $helper = new ProcessHelper('/tmp', output: $output);

        try {
            $helper->runAndTail('exit 3');
            static::fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            static::assertSame('Execution of exit 3 failed', $e->getMessage());
        }

        $stdout = $output->getStdout();
        static::assertStringContainsString('Start: exit 3', $stdout);
        static::assertStringContainsString('FAILED: exit 3', $stdout);
        static::assertStringNotContainsString('End: exit 3', $stdout);
        static::assertMatchesRegularExpression('/FAILED: exit 3\n> Time: \d+\.\d{2}ms\n/', $stdout);
    }

    public function testTimedOutCommandPrintsFailedStatusAndTime(): void
    {
        $output = new BufferedConsoleOutput();
        $helper = new ProcessHelper('/tmp', timeout: 0.2, output: $output);

        try {
            $helper->runAndTail('sleep 5');
            static::fail('expected ProcessTimedOutException');
        } catch (ProcessTimedOutException) {
            // expected
        }

        static::assertMatchesRegularExpression('/FAILED: sleep 5\n> Time: \d+\.\d{2}ms\n/', $output->getStdout());
    }

    public function testRunAndTailReplacesPhpBinPlaceholder(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'php_bin_test_');

        try {
            $helper = new ProcessHelper('/tmp', output: new BufferedConsoleOutput());
            $helper->runAndTail('echo %php.bin% > ' . $tempFile);

            static::assertFileExists($tempFile);
            static::assertStringContainsString(\PHP_BINARY, (string) file_get_contents($tempFile));
        } finally {
            @unlink($tempFile);
        }
    }

    public function testConsoleParallelRunsAllCommandsAndTagsOutput(): void
    {
        $projectDir = $this->makeFakeProjectDir(<<<'PHP'
            $argv = array_values(array_filter(array_slice($argv, 1), fn (string $a): bool => $a !== '-n'));
            echo 'argv=' . implode(' ', $argv) . "\n";
            exit(0);
            PHP);

        try {
            $output = new BufferedConsoleOutput();
            $helper = new ProcessHelper($projectDir, output: $output);

            $helper->consoleParallel([
                ['theme:compile', '--only=aaa'],
                ['theme:compile', '--only=bbb'],
                ['theme:compile', '--only=ccc'],
            ], 2);

            $stdout = $output->getStdout();
            static::assertStringContainsString('[#1 theme:compile --only=aaa] argv=theme:compile --only=aaa', $stdout);
            static::assertStringContainsString('[#2 theme:compile --only=bbb] argv=theme:compile --only=bbb', $stdout);
            static::assertStringContainsString('[#3 theme:compile --only=ccc] argv=theme:compile --only=ccc', $stdout);
        } finally {
            $this->removeDirectory($projectDir);
        }
    }

    public function testConsoleParallelRaisesWithCapturedStderr(): void
    {
        $projectDir = $this->makeFakeProjectDir(<<<'PHP'
            $argv = array_slice($argv, 1);
            if (in_array('--fail', $argv, true)) {
                fwrite(STDERR, "boom: something went wrong\n");
                exit(7);
            }
            echo "ok\n";
            exit(0);
            PHP);

        try {
            $output = new BufferedConsoleOutput();
            $helper = new ProcessHelper($projectDir, output: $output);

            try {
                $helper->consoleParallel([
                    ['theme:compile', '--fail'],
                    ['theme:compile', '--ok'],
                ], 2);
                static::fail('expected RuntimeException');
            } catch (\RuntimeException $e) {
                static::assertStringContainsString('Parallel execution failed', $e->getMessage());
                static::assertStringContainsString('boom: something went wrong', $e->getMessage());
                static::assertStringContainsString('exit 7', $e->getMessage());
            }

            static::assertStringContainsString('FAILED: parallel: 2 commands, 2 workers', $output->getStdout());
        } finally {
            $this->removeDirectory($projectDir);
        }
    }

    public function testConsoleParallelStopsLaunchingAfterFailure(): void
    {
        $projectDir = $this->makeFakeProjectDir(<<<'PHP'
            $argv = array_values(array_filter(array_slice($argv, 1), fn (string $a): bool => $a !== '-n'));
            [$marker, $stateFile] = [$argv[1] ?? '', $argv[2] ?? ''];
            if ($stateFile !== '') {
                file_put_contents($stateFile, $marker . "\n", FILE_APPEND | LOCK_EX);
            }
            exit($marker === 'fail' ? 1 : 0);
            PHP);
        $stateFile = (string) tempnam(sys_get_temp_dir(), 'parallel_state_');

        try {
            $helper = new ProcessHelper($projectDir, output: new BufferedConsoleOutput());

            try {
                $helper->consoleParallel([
                    ['cmd', 'fail', $stateFile],
                    ['cmd', 'ok-2', $stateFile],
                    ['cmd', 'ok-3', $stateFile],
                    ['cmd', 'ok-4', $stateFile],
                ], 1);
            } catch (\RuntimeException) {
                // expected
            }

            $launched = array_values(array_filter(
                explode("\n", (string) file_get_contents($stateFile)),
                static fn (string $line): bool => $line !== '',
            ));
            static::assertContains('fail', $launched);
            static::assertLessThan(4, \count($launched), 'queue should stop dispatching after a failure');
        } finally {
            @unlink($stateFile);
            $this->removeDirectory($projectDir);
        }
    }

    private function makeFakeProjectDir(string $phpBody): string
    {
        $dir = sys_get_temp_dir() . '/ph_test_' . bin2hex(random_bytes(6));
        mkdir($dir . '/bin', 0o755, true);
        file_put_contents($dir . '/bin/console', "<?php\n" . $phpBody . "\n");

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }
}
