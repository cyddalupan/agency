<?php

namespace App\Providers;

use App\Http\Middleware\CheckRole;
use App\Http\Middleware\EnsureUserIsEmployer;
use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\MigrateMakeCommand;
use Illuminate\Foundation\Console\EnvironmentCommand;
use App\Support\Display;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Transport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Timestamp display in Philippine time. Storage stays UTC; only the
        // rendering edge converts (card 6b0ee1d9). Usage in Blade:
        //   @phtime($model->created_at)
        //   @phtime($model->created_at, 'M d, Y H:i')
        //   @manila_now          -> now, Manila
        Blade::directive('phtime', function (string $expression) {
            $parts = preg_split('/,(?![^()]*\))/', $expression, 2);
            $when = trim($parts[0]);
            $fmt = isset($parts[1]) ? trim($parts[1]) : "'M d, Y g:i A'";

            return '<?php echo e(\App\Support\Display::phTime('.$when.', '.$fmt.')); ?>';
        });

        Blade::directive('manila_now', function (string $expression) {
            $fmt = trim($expression) !== '' ? trim($expression) : "'M d, Y g:i A'";

            return '<?php echo e(\App\Support\Display::phNow('.$fmt.')); ?>';
        });

        // Register Brevo API mail transport (port 587 blocked on this server)
        $this->app->make('mail.manager')->extend('brevo', function () {
            $apiKey = config('mail.mailers.brevo.api_key', env('BREVO_API_KEY'));
            $dsn = 'brevo+api://' . urlencode($apiKey) . '@default';
            return Transport::fromDsn($dsn);
        });

        // Share authenticated user with all employer-app views (both FRA and non-FRA)
        View::composer('layouts.employer-app', function ($view) {
            $view->with('user', Auth::user());
        });

        View::composer('layouts.employer-app-fra', function ($view) {
            $view->with('user', Auth::user());
        });

        // Register User policy for agency-scoped user management.
        Gate::policy(User::class, UserPolicy::class);

        // Card 6b0341cf42a2071fc8b38ea5: the `godmode` guard.
        //
        // AuthManager::createSessionDriver() ALWAYS constructs a plain
        // SessionGuard, so a custom driver cannot be injected that way — and a
        // plain SessionGuard on the `users` provider SHARES its session key
        // with `web`, meaning an agency login would open god mode. So a
        // `session` guard that names a `guard` class is built by the stock
        // code path and then instantiated as that class instead, re-running the
        // same public setters the factory uses. App\Auth\GodModeGuard only
        // overrides getName().
        // Card 6b0420a205f32d19776021d4: the `web` guard is buildable as
        // App\Auth\WebGuard through a custom driver. The stock
        // createSessionDriver() hard-codes `new SessionGuard(...)` and ignores
        // a `guard` key in config, so a config-only class hook does nothing
        // (verified: get_class(auth('web')) stayed SessionGuard). This mirrors
        // the stock factory exactly and only swaps the class.
        Auth::extend('web', function ($app, $name, array $config) {
            $guard = new \App\Auth\WebGuard(
                $name,
                $app['auth']->createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['config']->get('app.key'),
            );

            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }

            return $guard;
        });

        Auth::extend('godmode', function ($app, $name, array $config) {
            $class = $config['guard'] ?? \App\Auth\GodModeGuard::class;

            $guard = new $class(
                $name,
                $app['auth']->createUserProvider($config['provider'] ?? null),
                $app['session.store'],
                $app['request'],
                rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['config']->get('app.key'),
            );

            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            return $guard;
        });

        // 🔒 Card 6b03ee17b53899c76e313ab0 (Part A): refuse schema-destroying
        // artisan commands when the connection's database is `super_landas`,
        // regardless of --force. Keys on the database name, never on APP_ENV,
        // so a staging .env that points at prod is still caught. Registered as
        // a CommandStarting listener (not a command override) so it cannot be
        // bypassed by --database= and so scratch/test databases stay usable.
        //
        // This replaces blockDestructiveCommands(), which matched on APP_ENV,
        // exited 0, and was bypassable with --database=<other connection>.
        $this->blockDestructiveCommandsOnProduction();

        // Ensure middleware aliases are registered in both HTTP and Console/testing contexts.
        // bootstrap/app.php aliases are synced to the HTTP kernel, but the test framework
        // boots via the Console kernel which doesn't sync HTTP middleware aliases.
        $router = $this->app['router'];
        $router->aliasMiddleware('employer', EnsureUserIsEmployer::class);
        $router->aliasMiddleware('role', CheckRole::class);
        $router->aliasMiddleware('godmode.only', \App\Http\Middleware\EnsureIsGodMode::class);
    }

    /**
     * Refuse migrate:fresh / migrate:refresh / migrate:reset / db:wipe /
     * db:seed when the target database is `super_landas` (production).
     *
     * Exit code 3, written to STDERR. `--force` does not bypass it.
     */
    private function blockDestructiveCommandsOnProduction(): void
    {
        $this->app['events']->listen(
            \Illuminate\Console\Events\CommandStarting::class,
            \App\Listeners\RefuseDestructiveCommandsOnProduction::class
        );
    }
}
