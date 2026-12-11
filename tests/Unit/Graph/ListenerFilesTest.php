<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Graph;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A walk looks for an event's listeners only in the files that could register one: those in a
 * `Listeners` directory and those that write `listen` or `subscribe` (#141). Each way of
 * registering is still found, whatever case the call is written in.
 */
final class ListenerFilesTest extends TestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function listeners(): iterable
    {
        yield 'Event::listen() in a provider' => ['App\Handlers\NotifyWarehouse::handle', 'listens'];
        yield 'Event::LISTEN(), written in capitals' => ['App\Handlers\PrintLabel::handle', 'listens'];
        yield 'a typed handle() in a Listeners directory' => ['App\Listeners\AuditShipment::handle', 'listens'];
    }

    #[DataProvider('listeners')]
    public function test_each_registration_is_found(string $listener, string $kind): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/repro","require":{"laravel/framework":"11.*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn array('App\\\\' => array(\$baseDir . '/app'));\n",
            'app/Events/OrderShipped.php' => "<?php\nnamespace App\\Events;\nclass OrderShipped {}\n",
            'app/Services/Shipping.php' => "<?php\nnamespace App\\Services;\nuse App\\Events\\OrderShipped;\nclass Shipping\n{\n    public function ship(): void { event(new OrderShipped); }\n}\n",
            'app/Providers/AppServiceProvider.php' => <<<'PHP'
                <?php
                namespace App\Providers;
                use App\Events\OrderShipped;
                use App\Handlers\NotifyWarehouse;
                use Illuminate\Support\Facades\Event;
                class AppServiceProvider
                {
                    public function boot(): void
                    {
                        Event::listen(OrderShipped::class, NotifyWarehouse::class);
                    }
                }
                PHP,
            'app/Providers/LabelServiceProvider.php' => <<<'PHP'
                <?php
                namespace App\Providers;
                use App\Events\OrderShipped;
                use App\Handlers\PrintLabel;
                use Illuminate\Support\Facades\Event;
                class LabelServiceProvider
                {
                    public function boot(): void
                    {
                        Event::LISTEN(OrderShipped::class, [PrintLabel::class, 'handle']);
                    }
                }
                PHP,
            'app/Handlers/NotifyWarehouse.php' => "<?php\nnamespace App\\Handlers;\nclass NotifyWarehouse\n{\n    public function handle(\$event): void {}\n}\n",
            'app/Handlers/PrintLabel.php' => "<?php\nnamespace App\\Handlers;\nclass PrintLabel\n{\n    public function handle(\$event): void {}\n}\n",
            'app/Listeners/AuditShipment.php' => "<?php\nnamespace App\\Listeners;\nuse App\\Events\\OrderShipped;\nclass AuditShipment\n{\n    public function handle(OrderShipped \$event): void {}\n}\n",
        ]);

        $run = Cli::run(['reaches', 'App\Services\Shipping::ship', $listener, '--project', $this->project->root]);

        $this->assertSame(0, $run->exitCode, $run->output);
        $this->assertStringContainsString($kind.'  →  '.$listener, $run->output);
    }
}
