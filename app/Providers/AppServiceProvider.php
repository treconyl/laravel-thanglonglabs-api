<?php

namespace App\Providers;

use App\Models\Order;
use App\Models\Product;
use App\Models\RoleUser;
use App\Models\User;
use App\Models\Wallet\Wallet;
use App\Observers\OrderObserver;
use App\Observers\RoleUserObserver;
use App\Observers\SettingFieldObserver;
use App\Observers\SettingObserver;
use App\Observers\UserObserver;
use App\Policies\OrderPolicy;
use App\Policies\ProductPolicy;
use App\Policies\WalletPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Modules\Admin\Models\Setting;
use Modules\Admin\Models\SettingField;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Numeric route keys: a non-numeric value is a 404 instead of a Postgres 22P02 (500).
        // Registered here, before any route file loads. String ids opt out per route
        // (notifications use `whereUuid('id')`, mobile-ops proposals their own pattern).
        Route::patterns(array_fill_keys([
            'id', 'orderItemId', 'activity_log', 'address', 'admin', 'announcement', 'builder', 'category',
            'combo', 'customer', 'discount', 'face_type', 'frame_group', 'frame_type', 'item', 'material',
            'page', 'permission', 'post', 'product', 'product_category', 'role', 'ticket', 'transport_address', 'user',
        ], '[0-9]+'));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // N+1 guard: an unloaded relation throws everywhere except production (tests, local, staging).
        Model::preventLazyLoading(! app()->isProduction());

        User::observe(UserObserver::class);
        RoleUser::observe(RoleUserObserver::class);
        Order::observe(OrderObserver::class);
        SettingField::observe(SettingFieldObserver::class);
        Setting::observe(SettingObserver::class);

        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Wallet::class, WalletPolicy::class);

        $this->registerDatabaseMacros();
    }

    /**
     * Driver-specific SQL that Postgres (every real environment) and sqlite `:memory:` (tests) need.
     */
    protected function registerDatabaseMacros(): void
    {
        // `->caseInsensitive()` in migrations: ICU collation `ci_ai` (created by the users migration)
        // so codes / names / emails compare case- and accent-insensitively on Postgres. sqlite keeps
        // its default collation. Never use `ilike` or regex on these columns: Postgres refuses both
        // on a nondeterministic collation (plain `like` works).
        ColumnDefinition::macro('caseInsensitive', function (): ColumnDefinition {
            /** @var ColumnDefinition $this */
            return $this->collation(DB::connection()->getDriverName() === 'pgsql' ? 'ci_ai' : null);
        });

        // Case-insensitive regex match. `COLLATE "C"`: Postgres has no regex on `ci_ai` columns.
        QueryBuilder::macro('whereRegexpCi', function (string $column, string $pattern, bool $not = false, string $boolean = 'and'): QueryBuilder {
            /** @var QueryBuilder $this */
            $wrapped = $this->getGrammar()->wrap($column);

            $sql = match ($this->getConnection()->getDriverName()) {
                'pgsql' => $wrapped.' COLLATE "C" '.($not ? '!~*' : '~*').' ?',
                'sqlite' => ($not ? 'NOT ' : '')."regexp_ci(?, {$wrapped})",
            };

            if ($this->getConnection()->getDriverName() === 'sqlite') {
                $this->getConnection()->getPdo()->createFunction(
                    'regexp_ci',
                    fn (string $regex, ?string $value): ?int => $value === null ? null : (int) preg_match('/'.str_replace('/', '\/', $regex).'/i', $value),
                    2,
                );
            }

            return $this->whereRaw($sql, [$pattern], $boolean);
        });
    }
}
