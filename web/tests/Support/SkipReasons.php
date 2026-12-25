<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Writes down why each skipped test was skipped, one JSON line a test, into the file SKIP_REASONS_FILE names: Pest's
 * JUnit report only says that it was. The MariaDB tests' summary lists the reasons (.github/workflows/web-mariadb.yml,
 * which adds this extension to its copy of phpunit.xml). In parallel runs only.
 */
final class SkipReasons implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $file = (string) getenv('SKIP_REASONS_FILE');
        // The process that only deals a parallel run's files out takes no more listeners when it comes here: PHPUnit would
        // note a warning, and the run would end with an error though every test passed. The tests run in its workers.
        if ($file === '' || getenv('PARATEST') === false) {
            return;
        }
        $facade->registerSubscriber(new class($file) implements SkippedSubscriber
        {
            public function __construct(private readonly string $file) {}

            public function notify(Skipped $event): void
            {
                $test = $event->test();
                // A Pest test's class prints as its file.
                $name = $test instanceof TestMethod ? $test->testDox()->prettifiedClassName() : $test->file();
                $line = json_encode(['file' => str_replace(getcwd().'/', '', $name), 'why' => $event->message()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                // The processes of a parallel run write into the same file.
                file_put_contents($this->file, $line."\n", FILE_APPEND | LOCK_EX);
            }
        });
    }
}
