<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Paeire\LaravelDeployWatch\Queue\SerializedReader;
use Paeire\LaravelDeployWatch\Queue\UnreadableJob;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

class QueueTest extends TestCase
{
    use ReviewsQueues;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => false,
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::dropIfExists('jobs');
        Schema::create('jobs', function ($table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    public static function changes(): array
    {
        $order = fn () => tap(new Jobs\V1\Order, fn ($order) => $order->setAttribute('id', 1));

        return [
            'nothing changed' => [fn () => new Jobs\V1\Same('a'), []],
            'class removed' => [fn () => new Jobs\V1\Removed('a'), ['missing_class']],
            'property renamed' => [fn () => new Jobs\V1\Renamed('a'), ['missing_property', 'removed_property']],
            'optional argument added' => [fn () => new Jobs\V1\Extended('a'), ['missing_property']],
            'type changed to an incompatible one' => [fn () => new Jobs\V1\Retyped('a'), ['changed_property']],
            'type changed to one that converts' => [fn () => new Jobs\V1\Retyped('7'), []],
            'type changed without SerializesModels' => [fn () => new Jobs\V1\Strict('7'), ['changed_property']],
            'visibility changed' => [fn () => new Jobs\V1\Hidden('a'), ['changed_property']],
            'visibility changed without SerializesModels' => [fn () => new Jobs\V1\PlainHidden('a'), []],
            'property removed' => [fn () => new Jobs\V1\Trimmed('a', 'b'), ['removed_property']],
            'property that is only set while running' => [fn () => new Jobs\V1\Lazy('a'), []],
            'property assigned by the constructor' => [fn () => new Jobs\V1\Assigned('a'), ['missing_property', 'removed_property']],
            'method removed' => [fn () => new Jobs\V1\Unhandled('a'), ['missing_method']],
            'nested class removed' => [fn () => new Jobs\V1\Nested(['x' => [new Jobs\V1\Line('a')]]), ['missing_class']],
            'enum case kept' => [fn () => new Jobs\V1\WithStatus(Jobs\V1\Status::Paid), []],
            'enum case removed' => [fn () => new Jobs\V1\WithStatus(Jobs\V1\Status::Late), ['missing_class']],
            'model kept' => [fn () => new Jobs\V1\WithModel($order()), []],
            'model of another type' => [fn () => new Jobs\V1\OtherModel($order()), ['changed_property']],
            'empty model' => [fn () => new Jobs\V1\OtherModel(null), []],
            'listener method removed' => [fn () => new CallQueuedListener(Jobs\V1\Listener::class, 'handle', [new Jobs\V1\Event('a')]), ['missing_method']],
        ];
    }

    #[DataProvider('changes')]
    public function test_it_finds_what_the_new_code_breaks(callable $job, array $codes): void
    {
        $this->push($job());

        $report = $this->queueReport();

        $this->assertSame($codes, $this->codes($report), json_encode($report, JSON_PRETTY_PRINT));
        $this->assertSame(array_diff($codes, ['removed_property']) === [], $report['passes']);
    }

    #[DataProvider('changes')]
    public function test_its_answer_matches_what_php_does(callable $job, array $codes): void
    {
        $command = $this->upgrade(serialize($job()));
        $breaks = array_diff($codes, ['removed_property', 'missing_method']) !== [];

        if (str_contains($command, 'ModelIdentifier') || str_contains($command, 'CallQueuedListener')) {
            $this->expectNotToPerformAssertions();

            return;
        }

        try {
            $restored = @unserialize($command);
            $failed = $restored === false || str_contains(print_r($restored, true), '__PHP_Incomplete_Class');

            foreach ((new \ReflectionClass($restored))->getProperties() as $property) {
                $failed = $failed || ($property->isPromoted() && ! $property->isInitialized($restored));
                $failed = $failed || ($property->getName() === 'title' && ! $property->isInitialized($restored));
            }
        } catch (Throwable) {
            $failed = true;
        }

        $this->assertSame($breaks, $failed);
    }

    public function test_the_jobs_of_laravel_itself_have_no_findings(): void
    {
        $user = (new AnonymousNotifiable)->route('mail', 'a@example.test');

        Mail::to('a@example.test')->queue(new Jobs\V1\Mailed(new Jobs\V1\Line('x')));
        Notification::send([$user], new Jobs\V1\Notified('a'));
        Queue::push(new BroadcastEvent(new Jobs\V1\Event('a')));
        Queue::push(new CallQueuedListener(Jobs\V1\Listener::class, 'handle', [new Jobs\V1\Event('a')]));
        Bus::chain([new Jobs\V1\Same('a'), Bus::batch([new Jobs\V1\Batched('b')])])->onQueue('chain')->dispatch();

        $report = $this->queueReport();
        $this->assertSame(5, $report['jobs']);
        $this->assertSame([], $report['findings']);
    }

    public function test_it_never_builds_or_runs_a_job(): void
    {
        Queue::push(new Jobs\V1\Booby('a'));
        gc_collect_cycles();
        Jobs\V1\Booby::$calls = [];

        $this->assertTrue($this->queueReport()['passes']);
        $this->assertSame([], Jobs\V1\Booby::$calls);
        $this->assertSame(1, DB::table('jobs')->whereNull('reserved_at')->where('attempts', 0)->count());
    }

    public function test_it_never_prints_the_values_of_a_job(): void
    {
        $this->push(new Jobs\V1\Retyped('top-secret'));
        $this->push(new Jobs\V1\Renamed('top-secret'));

        $this->artisan('deploy-watch:queue', ['-v' => true])->doesntExpectOutputToContain('top-secret')->assertExitCode(1);
        putenv('SHELL_VERBOSITY');
        unset($_ENV['SHELL_VERBOSITY'], $_SERVER['SHELL_VERBOSITY']);
        $this->assertStringNotContainsString('top-secret', json_encode($this->queueReport()));
    }

    public function test_it_reads_encrypted_jobs(): void
    {
        Queue::push(new Jobs\V1\Secret('a'));
        $this->assertTrue($this->queueReport()['passes']);

        $payload = json_decode(DB::table('jobs')->value('payload'), true);
        $command = $this->upgrade($this->app[Encrypter::class]->decrypt($payload['data']['command']));
        $payload['data']['command'] = $this->app[Encrypter::class]->encrypt($command);
        DB::table('jobs')->update(['payload' => json_encode($payload)]);
        $this->assertSame(['missing_class'], $this->codes($this->queueReport()));

        config(['app.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
        $this->app->forgetInstance('encrypter');
        $report = $this->queueReport();
        $this->assertSame(['unreadable_job'], $this->codes($report));
        $this->assertStringContainsString('APP_KEY', $report['findings'][0]['message']);
    }

    public function test_it_follows_chained_jobs(): void
    {
        Bus::chain([new Jobs\V1\Same('a'), new Jobs\V1\Same('b'), new Jobs\V1\Removed('c')])->dispatch();
        $this->upgradeQueue();

        $this->assertSame(['missing_class'], $this->codes($this->queueReport()));
    }

    public function test_it_says_that_a_closure_was_not_checked(): void
    {
        dispatch(function (): void {});

        $report = $this->queueReport();
        $this->assertTrue($report['passes']);
        $this->assertSame(['closure_not_checked'], $this->codes($report));
        $this->artisan('deploy-watch:queue', ['--strict' => true])->assertExitCode(1);
    }

    public function test_it_groups_equal_problems_and_counts_every_state(): void
    {
        $this->push(new Jobs\V1\Removed('a'));
        $this->push(new Jobs\V1\Removed('b'), 'emails');
        Queue::later(60, new Jobs\V1\Removed('c'));
        $this->upgradeQueue();
        DB::table('jobs')->where('queue', 'emails')->update(['reserved_at' => Carbon::now()->getTimestamp()]);

        $report = $this->queueReport();

        $this->assertCount(1, $report['findings']);
        $this->assertSame(3, $report['findings'][0]['jobs']);
        $this->assertSame(['database:default', 'database:emails'], $report['findings'][0]['queues']);
        $this->assertSame([1, 1, 0], [$report['queues'][0]['waiting'], $report['queues'][0]['delayed'], $report['queues'][0]['reserved']]);
        $this->assertSame([0, 0, 1], [$report['queues'][1]['waiting'], $report['queues'][1]['delayed'], $report['queues'][1]['reserved']]);
        $this->assertSame(['emails'], array_column($this->queueReport(['--queue' => ['emails']])['queues'], 'queue'));
    }

    public function test_ignored_classes_are_skipped(): void
    {
        $this->push(new Jobs\V1\Removed('a'));

        $this->assertTrue($this->queueReport(['--ignore' => [Jobs\V2\Removed::class]])['passes']);
        $this->assertTrue($this->queueReport(['--ignore' => ['Paeire\LaravelDeployWatch\Tests\Jobs\V2\*']])['passes']);

        config(['deploy-watch.ignored_jobs' => [Jobs\V2\Removed::class]]);
        $this->assertSame(1, $this->queueReport()['queues'][0]['ignored']);
    }

    public function test_an_alias_for_the_old_name_is_enough(): void
    {
        $payload = $this->push(new Jobs\V1\Same('a'));
        DB::table('jobs')->update(['payload' => str_replace('V2\\\\Same', 'V9\\\\Same', $payload)]);
        $this->assertSame(['missing_class'], $this->codes($this->queueReport()));

        class_alias(Jobs\V2\Same::class, 'Paeire\LaravelDeployWatch\Tests\Jobs\V9\Same');
        $this->assertTrue($this->queueReport()['passes']);
    }

    public function test_the_limit_is_reported(): void
    {
        foreach (range(1, 230) as $number) {
            $this->push(new Jobs\V1\Same((string) $number));
        }

        $this->assertSame(230, $this->queueReport()['jobs']);

        $report = $this->queueReport(['--limit' => 120]);
        $this->assertSame(120, $report['jobs']);
        $this->assertFalse($report['complete']);
        $this->assertSame(['queue_partly_checked'], $this->codes($report));
        $this->artisan('deploy-watch:queue', ['--limit' => '0'])->assertExitCode(2);
    }

    public function test_it_never_says_that_an_unsupported_queue_is_fine(): void
    {
        Queue::extend('unlisted', fn () => new class implements ConnectorInterface
        {
            public function connect(array $config): \Illuminate\Contracts\Queue\Queue
            {
                $queue = Mockery::mock(\Illuminate\Contracts\Queue\Queue::class);
                $queue->shouldReceive('setConnectionName', 'setContainer', 'setConfig')->andReturnSelf();

                return $queue;
            }
        });
        config(['queue.connections.unlisted' => ['driver' => 'unlisted']]);

        $report = $this->queueReport(['--connection' => ['unlisted']]);
        $this->assertSame(['queue_not_checked'], $this->codes($report));
        $this->assertStringContainsString('its driver', $report['findings'][0]['message']);
        $this->assertFalse($report['complete']);

        $report = $this->queueReport(['--connection' => ['nowhere']]);
        $this->assertSame(['queue_not_checked'], $this->codes($report));
        $this->assertFalse($report['complete']);

        $report = $this->queueReport(['--connection' => ['sync']]);
        $this->assertSame(['nothing_to_check'], $this->codes($report));
        $this->artisan('deploy-watch:queue', ['--connection' => ['nowhere'], '--strict' => true])->assertExitCode(1);
        $this->artisan('deploy-watch:queue', ['--connection' => ['nowhere']])->expectsOutputToContain('that could be checked')->assertExitCode(0);
    }

    public function test_it_uses_the_queues_that_the_workers_reported(): void
    {
        config(['queue.default' => 'sync', 'queue.connections.redis' => config('queue.connections.database')]);
        $this->startWorker('emails, reports');

        $this->assertSame(['default', 'emails', 'reports'], array_column($this->queueReport()['queues'], 'queue'));
    }

    public function test_a_queue_that_cannot_be_read_fails_without_details(): void
    {
        config(['queue.connections.database.table' => 'missing_jobs']);

        DB::commit();
        $code = Artisan::call('deploy-watch:queue', ['--json' => true]);
        $output = Artisan::output();
        DB::beginTransaction();

        $this->assertSame(1, $code);
        $this->assertStringNotContainsString('select', $output);
        $this->assertFalse(json_decode($output, true)['passes']);
    }

    public function test_it_does_not_need_the_package_tables(): void
    {
        $this->push(new Jobs\V1\Same('a'));
        config(['deploy-watch.connection' => 'missing']);
        $this->onServer('web-1');

        $report = $this->queueReport();
        $this->assertTrue($report['passes']);
        $this->assertSame(['workers_not_read'], $this->codes($report));
        $this->assertFalse($report['complete']);
    }

    public function test_a_payload_that_is_not_valid_is_an_error(): void
    {
        $handler = CallQueuedHandler::class.'@call';
        $bodies = [
            'not json',
            '{"job":5}',
            json_encode(['job' => $handler, 'data' => []]),
            json_encode(['job' => $handler, 'data' => ['command' => 'O:8:"stdClass":1:{']]),
            json_encode(['job' => $handler, 'displayName' => ['a'], 'data' => ['commandName' => ['b'], 'command' => ['c']]]),
            json_encode(['job' => $handler, 'data' => ['command' => 'O:13:"../../evil.ph":0:{}']]),
            json_encode(['job' => 'App\Gone@run', 'data' => []]),
        ];

        foreach ($bodies as $body) {
            DB::table('jobs')->delete();
            DB::table('jobs')->insert(['queue' => 'default', 'payload' => $body, 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]);

            $report = $this->queueReport();
            $this->assertFalse($report['passes'], $body);
            $this->assertSame(1, $report['queues'][0]['failing']);
        }
    }

    public function test_a_job_that_is_too_large_is_a_warning_and_uses_little_memory(): void
    {
        $chain = 'O:8:"stdClass":0:{}';

        foreach (range(1, 2000) as $level) {
            $chain = 'O:8:"stdClass":1:{s:7:"chained";a:1:{i:0;'.serialize($chain).'}}';
        }

        $commands = [
            'O:8:"stdClass":1:{i:0;'.str_repeat('a:1:{i:0;', 5000),
            serialize((object) ['a' => range(1, 100001)]),
            serialize((object) ['a' => str_repeat('x', 17000000)]),
            $chain,
        ];

        foreach ($commands as $command) {
            $this->insert($command);
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $report = $this->queueReport();

            $this->assertSame(['job_not_checked'], $this->codes($report));
            $this->assertTrue($report['passes']);
            $this->assertFalse($report['complete']);
            $this->assertLessThan(200000000, memory_get_peak_usage() - $before);
        }
    }

    public function test_the_number_of_findings_is_limited(): void
    {
        $classes = implode('', array_map(fn (int $number) => "i:{$number};O:".strlen("Gone{$number}").":\"Gone{$number}\":0:{}", range(1, 5000)));
        $this->insert('O:8:"stdClass":1:{s:1:"a";a:5000:{'.$classes.'}}');
        $this->assertCount(21, $this->queueReport()['findings']);

        DB::table('jobs')->delete();
        DB::table('jobs')->insert(array_map(fn (int $number) => [
            'queue' => 'default', 'payload' => json_encode(['job' => "Gone{$number}@run"]), 'attempts' => 0, 'available_at' => 1, 'created_at' => 1,
        ], range(1, 250)));

        $report = $this->queueReport();
        $this->assertCount(201, $report['findings']);
        $this->assertSame('more_findings', $report['findings'][200]['code']);
        $this->assertSame('error', $report['findings'][200]['severity']);
        $this->assertSame(250, $report['queues'][0]['failing']);
    }

    public function test_a_name_in_a_job_cannot_create_files(): void
    {
        $facades = fn () => glob(storage_path('framework/cache/facade-*.php'));
        $before = $facades();

        foreach (['Facades\App\Anything', 'facades\App\Other', '\Facades\App\Third'] as $class) {
            $this->insert('O:'.strlen($class).":\"{$class}\":0:{}");
            $this->assertFalse($this->queueReport()['passes']);
        }

        $this->assertSame($before, $facades());
    }

    public function test_a_class_that_does_not_load_is_a_finding(): void
    {
        spl_autoload_register($loader = function (string $class): void {
            if ($class === 'Paeire\LaravelDeployWatch\Tests\Jobs\V2\BrokenOrder') {
                throw new \ParseError('syntax error');
            }
        }, prepend: true);

        $command = $this->upgrade(serialize(new Jobs\V1\WithModel(null)));
        $order = 'O:'.strlen('Paeire\LaravelDeployWatch\Tests\Jobs\V2\BrokenOrder').':"Paeire\LaravelDeployWatch\Tests\Jobs\V2\BrokenOrder":0:{}';
        $this->insert(str_replace('s:5:"order";N;', 's:5:"order";'.$order, $command));

        $this->assertSame(['broken_class'], $this->codes($this->queueReport()));
        spl_autoload_unregister($loader);
    }

    #[DataProvider('names')]
    public function test_a_property_name_is_accepted_when_php_accepts_it(string $name, bool $valid): void
    {
        $class = Jobs\V2\Strict::class;
        $command = 'O:'.strlen($class).":\"{$class}\":1:{s:".strlen($name).":\"{$name}\";N;}";
        $this->insert($command);

        $this->assertSame($valid, @unserialize($command) !== false);
        $this->assertSame($valid, ! in_array('unreadable_job', $this->codes($this->queueReport()), true));
    }

    public static function names(): array
    {
        return [
            'empty' => ['', true],
            'plain' => ['delay', true],
            'protected' => ["\0*\0delay", true],
            'private' => ["\0App\Job\0delay", true],
            'null byte inside' => ["a\0b", true],
            'only a null byte' => ["\0", false],
            'without an end' => ["\0delay", false],
            'without a class' => ["\0\0delay", false],
            'without a name' => ["\0*\0", false],
        ];
    }

    public function test_a_class_whose_file_is_missing_is_explained(): void
    {
        spl_autoload_register($loader = function (string $class): void {
            if ($class === 'App\StaleClass') {
                include '/nowhere/StaleClass.php';
            }
        });

        $this->insert('O:14:"App\StaleClass":0:{}');
        $report = $this->queueReport();
        spl_autoload_unregister($loader);

        $this->assertSame(['broken_class'], $this->codes($report));
        $this->assertStringContainsString('composer dump-autoload', $report['findings'][0]['message']);
        $this->assertStringNotContainsString('nowhere', $report['findings'][0]['message']);
    }

    public function test_a_constant_that_is_not_an_enum_case_is_an_error(): void
    {
        $command = $this->upgrade(serialize(new Jobs\V1\WithStatus(Jobs\V1\Status::Paid)));
        $name = 'Paeire\LaravelDeployWatch\Tests\Jobs\V2\Status:';
        $this->insert(str_replace('E:'.strlen($name.'Paid').":\"{$name}Paid\"", 'E:'.strlen($name.'FIRST').":\"{$name}FIRST\"", $command));

        $this->assertSame(['missing_class'], $this->codes($this->queueReport()));
    }

    public function test_a_format_that_cannot_be_checked_is_a_warning(): void
    {
        $this->insert('O:8:"stdClass":1:{s:1:"a";C:11:"ArrayObject":2:{ab}}');

        $report = $this->queueReport();
        $this->assertContains('format_not_checked', $this->codes($report));
        $this->assertFalse($report['complete']);
    }

    public function test_it_checks_other_connections_that_have_jobs(): void
    {
        config(['queue.default' => 'sync', 'queue.connections.nowhere' => ['driver' => 'database', 'table' => 'missing_jobs', 'connection' => 'missing']]);
        config(['queue.connections.same' => config('queue.connections.database')]);
        Queue::connection('database')->push(new Jobs\V1\Removed('a'));
        $this->upgradeQueue();

        $report = $this->queueReport();
        $this->assertSame(['missing_class'], $this->codes($report));
        $this->assertSame(['database'], array_column($report['queues'], 'connection'));
        $this->assertContains('nowhere', $report['skipped']);

        DB::table('jobs')->delete();
        $report = $this->queueReport();
        $this->assertTrue($report['passes']);
        $this->assertFalse($report['complete']);
        $this->artisan('deploy-watch:queue')
            ->expectsOutputToContain('that could be checked')
            ->doesntExpectOutputToContain('Every waiting job')
            ->assertExitCode(0);
    }

    public function test_the_display_name_does_not_hide_a_job(): void
    {
        config(['deploy-watch.ignored_jobs' => ['App\Old']]);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => json_encode(['job' => 'Gone@run', 'displayName' => 'App\Old']), 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]);

        $this->assertFalse($this->queueReport()['passes']);
    }

    public function test_names_from_a_job_cannot_change_the_output(): void
    {
        $name = "App\\<fg=red>Job</>\e[31m\nOK";
        DB::table('jobs')->insert(['queue' => "q\e[2J", 'payload' => json_encode(['job' => $name, 'displayName' => $name]), 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]);

        Artisan::call('deploy-watch:queue');
        $output = Artisan::output();
        $this->assertStringNotContainsString("\e[31m", $output);
        $this->assertStringNotContainsString("\e[2J", $output);
        $this->assertStringContainsString('<fg=red>', $output);
    }

    public function test_the_reader_understands_what_php_writes(): void
    {
        $value = SerializedReader::read(serialize([1, -2.5, INF, true, null, "a\";\0é", ['k' => new Jobs\V1\Line('x')], Jobs\V1\Status::Late]));

        $this->assertSame(['int', 'float', 'float', 'bool', 'null', 'string', 'array', 'enum'], array_column($value->items, 'type'));
        $this->assertSame("a\";\0é", $value->items[5]->value);
        $this->assertSame('x', $value->items[6]->items['k']->property('sku')->text());

        foreach (['', 'x', 'i:1', 's:5:"a";', 'a:2:{i:0;i:1;}', 's:-1:"";', 'i:1;i:2;', 'a:999999999:{}', 'O:3:"A":0:{}', 'i:abc;', 'b:2;', 'd:x;', 'i: 5;', 'a:1:{i:0;r:99;}', 'r:1;'] as $invalid) {
            try {
                $restored = unserialize($invalid);
            } catch (Throwable) {
                $restored = false;
            }

            $this->assertFalse($restored, $invalid);

            try {
                SerializedReader::read($invalid);
                $this->fail($invalid);
            } catch (UnreadableJob) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function insert(string $command): void
    {
        DB::table('jobs')->delete();
        DB::table('jobs')->insert([
            'queue' => 'default', 'payload' => json_encode(['job' => CallQueuedHandler::class.'@call', 'data' => ['command' => $command]]),
            'attempts' => 0, 'available_at' => 1, 'created_at' => 1,
        ]);
    }

    private function push(object $job, ?string $queue = null): string
    {
        Queue::push($job, queue: $queue);
        $this->upgradeQueue();

        return DB::table('jobs')->orderByDesc('id')->value('payload');
    }

    private function upgradeQueue(): void
    {
        DB::table('jobs')->orderBy('id')->each(
            fn (object $row) => DB::table('jobs')->where('id', $row->id)->update(['payload' => $this->upgrade($row->payload)]),
        );
    }
}
