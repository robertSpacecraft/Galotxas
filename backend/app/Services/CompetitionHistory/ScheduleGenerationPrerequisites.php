<?php

namespace App\Services\CompetitionHistory;

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\PublicIdentityAuthorization;
use App\Models\Round;
use App\Models\Team;
use App\Models\User;
use App\Models\Venue;
use App\Services\Transactions\ReadCommittedSession;
use Closure;
use Illuminate\Auth\Authenticatable;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\GuardsAttributes;
use Illuminate\Database\Eloquent\Concerns\HasAttributes;
use Illuminate\Database\Eloquent\Concerns\HasEvents;
use Illuminate\Database\Eloquent\Concerns\HasGlobalScopes;
use Illuminate\Database\Eloquent\Concerns\HasRelationships;
use Illuminate\Database\Eloquent\Concerns\HasTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUniqueIds;
use Illuminate\Database\Eloquent\Concerns\HidesAttributes;
use Illuminate\Database\Eloquent\Concerns\PreventsCircularRecursion;
use Illuminate\Database\Eloquent\Concerns\TransformsToResource;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\HasCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Foundation\Exceptions\Renderer\Listener;
use Illuminate\Notifications\HasDatabaseNotifications;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\RoutesNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Traits\ForwardsCalls;
use Laravel\Sanctum\HasApiTokens;
use LogicException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;

/** Local, unwired prerequisite for the audited D07-D10 graph; see doc39 §30. */
final class ScheduleGenerationPrerequisites
{
    private const FRAMEWORK_SOURCES = [
        Model::class => 'c4c2a8e8755df5e912ec941f8881dcc515ff3802211855874e6b839469ddc3dc',
        \Illuminate\Foundation\Auth\User::class => 'b6c28d33e736fce06e0310b8ae218977eed96741deec7ab835d31e505f6c4609',
        Pivot::class => '0f43eed2de66d4254890763dea229474cc4739786be4bd31e9ca9df891a09e2c',
        HasAttributes::class => '2c9a5f7be68fa42b10e149f7b9aa2b318eab421c46d23ee36ad23b0c5db42c0d',
        HasEvents::class => '71152dc3e696b917c3e46dcf598285a882caa9f8bda386126e5f271a1cbd087d',
        HasGlobalScopes::class => 'f10aae6c87cdd84a16f1daa92c99f74abc5bdd25f6b3f2c3cc099f742b7acf77',
        HasRelationships::class => '733f895df31b006008f771925a1356d495c053ea73ba17f9a085729c679388a2',
        HasTimestamps::class => '3ec48c148381fbb4c2c2be7a4a50a05a0a80732a521f4c2937f78dc613544873',
        HasUniqueIds::class => 'c66f346a6b8d205758773d0283bbd33ad5a465d06af8a23f7f05cfd1f6565b66',
        HidesAttributes::class => '257321651af79f730446cdc3c3ab07520d08c2381c1a40209940d66753a660f5',
        GuardsAttributes::class => '0ffecda662a87c4f7f925fff5f788542be48c5fb0ec3f16828e507f865719010',
        PreventsCircularRecursion::class => 'f997a287dc9153687ef870b1f1ea23bf1ecba974567ab3c8a514ec3c9aaf01bf',
        TransformsToResource::class => 'e30570c5f7750017b7826b1c1afb595a5c38afa742ac1232580476d2709283d4',
        ForwardsCalls::class => 'b90103bc7248a11bd7629c525e064a45a50dd93ae0d836bcb79937e63f0b3568',
        HasCollection::class => 'a11f39050a112227730ea0514467daab9286752f54f0877fa6b78fa511adf7c2',
        Authenticatable::class => '9f2f7db979a7d557cfc92fa53aca95ba039ce3b18b75282f9ffb185176f30e5e',
        Authorizable::class => 'cf354171da2dc4c29bf05122804ec45d31c90c644403cce6bf724770f453923c',
        CanResetPassword::class => 'b13e21923f19afa3f7d27913996b8c49da8d2e4790c8a4dbb5632b0d23b9bfea',
        MustVerifyEmail::class => '4a80ac1802a6f8da8d3ef13318caa9aece348cbc5f15519edb815751c00d5a6b',
        HasApiTokens::class => '7400600b832dc377ac5f51d051a917775f6efc0d2176a1de7bd7826499ae6509',
        HasFactory::class => 'b6cb2b164e90168e80963a5549541f5f3188a3ec8cfd368bf3611bd94fbd46a7',
        Notifiable::class => '573fa9bb96fa392434450c9cd9deb8d4e40a5bb93c140a648267b48dfa0433ac',
        HasDatabaseNotifications::class => 'a7a163aa1f98a0ae4cd2135905b6852e29a850beb4296aa72c44c37d22832135',
        RoutesNotifications::class => '82891713db67f6df9ea3b400c9905d26da7834b51d26f53dd3bdb1d7f6a78497',
        AsPivot::class => '1171d10bc35e92b36a934e6cd3135dd1179fb3b4fc41e93d0302ed11e3437c3d',
    ];

    // Executable model definitions (relations, casts, traits and boot included).
    // A change requires review, not an automatic refresh of these fingerprints.
    private const MODEL_SOURCES = [
        Championship::class => '3005206601d15088437c1db59605fca116fa331a0764a827fb0a301f2bc06f59',
        Category::class => '546008dbd9d09f3cb69f077ab5cafc7f9421dc0baec20a71037f61c75696da3f',
        CategoryOfficialResult::class => '6ef00852c6d9fc26c9ba056b3a815ad2c2d11b9caf84909988caa8a3334d729d',
        Round::class => '5074fbf854d5473b08fb4b0e1643750be7c934417601926883295535f6b94c6f',
        GameMatch::class => 'a5380235d2b51696d30c95ff27c1a84be21f078a8f6de2e53fed46f2176e437d',
        CategoryEntry::class => '2cd301a3eec724de8ae2cd93f7c016582d75912c275ebb0381a258b265a34b5e',
        Team::class => 'fd70719e89705ba05b95c2d7376c20b748db11199756bce5f70bfc5da5398732',
        Venue::class => '5c75c231af218e7278ac18e873e714b8aa1cb65a60a01d9f633bdd337a59f1d6',
        Player::class => 'f24c6fa28eee111ec4be936883898cbda90cc4d64f63387cb491f19e33608154',
        User::class => 'bfd595a0646eb8f839e31c092e203351f4f2bb642c75ac0ffdc517a8c0b9b751',
        PublicIdentityAuthorization::class => '92fe562f5b91f79b5da249d16b4918b7edc79b50647b194647bfcc8a368a36f7',
        CategoryEntryWithdrawal::class => 'a6bca02547420fc572bfdd992265cb872980813bff7e1a6e3ef02a5e5fe9eb62',
        Pivot::class => '0f43eed2de66d4254890763dea229474cc4739786be4bd31e9ca9df891a09e2c',
    ];

    public function assertSupported(): void
    {
        $connection = DB::connection();
        if ($connection::class !== MariaDbConnection::class || $connection->getDriverName() !== 'mariadb'
            || Model::getConnectionResolver() !== DB::getFacadeRoot()) {
            throw new LogicException('Se requiere el resolver MariaDB original antes del preflight de calendario.');
        }
        ReadCommittedSession::capture($connection, true, 'El preflight de calendario requiere una raíz propia.');
        $manager = app('db.transactions');
        if ($manager->getPendingTransactions()->isNotEmpty() || $manager->getCommittedTransactions()->isNotEmpty()) {
            throw new LogicException('Hay callbacks transaccionales pendientes de revisión.');
        }
        // Resolve a framework service known to cache its database store outside E6.
        app(RateLimiter::class);
        $this->assertConnection();
        $this->assertModels();
        foreach (array_keys(self::MODEL_SOURCES) as $class) {
            $model = new $class;
            if ($model->getConnection() !== $connection) {
                throw new LogicException('El modelo requiere una conexión no autorizada.');
            }
        }
        // Never trust a successful boot to imply the absence of extensions.
        $this->assertModels();
        $this->assertConnection();
    }

    private function assertConnection(): void
    {
        $connection = DB::connection();
        $hooks = (function (): array {
            return [$this->beforeStartingTransaction, $this->beforeExecutingCallbacks];
        })->call($connection);
        if ($hooks !== [[], []]) {
            throw new LogicException('Los hooks de conexión requieren revisión antes del calendario.');
        }
        foreach ([TransactionBeginning::class, TransactionCommitting::class, TransactionCommitted::class,
            TransactionRolledBack::class, StatementPrepared::class, QueryExecuted::class] as $event) {
            $dispatcher = $connection->getEventDispatcher();
            $this->assertDispatcher($dispatcher);
            $listeners = $dispatcher->getListeners($event);
            if ($event === QueryExecuted::class) {
                $raw = $dispatcher->getRawListeners()[$event] ?? [];
                $reviewed = array_filter($raw, static function ($listener): bool {
                    $reflection = $listener instanceof Closure ? new ReflectionFunction($listener) : null;

                    return $reflection?->getClosureThis() instanceof Listener
                        && $reflection->getClosureThis()::class === Listener::class
                        && $reflection->getName() === 'onQueryExecuted';
                });
                if (count($reviewed) === count($listeners)) {
                    continue;
                }
            }
            if ($listeners !== []) {
                throw new LogicException('Los eventos de conexión requieren revisión antes del calendario.');
            }
        }
    }

    private function assertModels(): void
    {
        foreach (self::FRAMEWORK_SOURCES as $class => $hash) {
            if (hash_file('sha256', (new ReflectionClass($class))->getFileName()) !== $hash) {
                throw new LogicException('El framework del grafo de calendario requiere reauditoría.');
            }
        }
        $dispatcher = Model::getEventDispatcher();
        $this->assertDispatcher($dispatcher);
        $state = (static function (): array {
            return [self::$bootedCallbacks, self::$traitInitializers, self::$relationResolvers,
                self::$lazyLoadingViolationCallback, self::$discardedAttributeViolationCallback,
                self::$missingAttributeViolationCallback];
        })->bindTo(null, Model::class)();
        if (array_filter(array_slice($state, 3)) !== []) {
            throw new LogicException('Los callbacks globales de modelo requieren revisión.');
        }
        foreach ([Builder::class, \Illuminate\Database\Query\Builder::class,
            Relation::class] as $builder) {
            if ((new ReflectionProperty($builder, 'macros'))->getValue() !== []) {
                throw new LogicException('Las macros de consulta requieren revisión antes del calendario.');
            }
        }
        if (Model::isAutomaticallyEagerLoadingRelationships()) {
            throw new LogicException('La carga automática de relaciones requiere revisión.');
        }
        $collections = (new ReflectionProperty(Model::class, 'resolvedCollectionClasses'))->getValue();
        foreach (self::MODEL_SOURCES as $class => $hash) {
            $reflection = new ReflectionClass($class);
            if (hash_file('sha256', $reflection->getFileName()) !== $hash) {
                throw new LogicException('La definición del grafo de calendario requiere reauditoría.');
            }
            foreach (['booting', 'booted', 'retrieved', 'creating', 'created', 'saving', 'saved',
                'updating', 'updated', 'deleting', 'deleted', 'replicating', 'restoring', 'restored'] as $event) {
                if ($dispatcher->getListeners("eloquent.{$event}: {$class}") !== []) {
                    throw new LogicException('Los eventos de modelo requieren revisión antes del calendario.');
                }
            }
            foreach ($state[0][$class] ?? [] as $callback) {
                $framework = new ReflectionMethod(Model::class, 'bootHasEvents');
                $site = $callback instanceof Closure ? new ReflectionFunction($callback) : null;
                if ($site === null || $site->getFileName() !== $framework->getFileName()
                    || $site->getStartLine() < $framework->getStartLine() || $site->getEndLine() > $framework->getEndLine()
                    || $site->getClosureCalledClass()?->getName() !== $class) {
                    throw new LogicException('Los callbacks de boot requieren revisión antes del calendario.');
                }
            }
            if (array_diff($state[1][$class] ?? [], ['initializeHasAttributes']) !== []
                || (Model::getAllGlobalScopes()[$class] ?? []) !== []
                || ($collections[$class] ?? Collection::class) !== Collection::class) {
                throw new LogicException('Los scopes o inicializadores requieren revisión antes del calendario.');
            }
            for ($parent = $reflection; $parent; $parent = $parent->getParentClass()) {
                if ($parent->getAttributes() !== [] || ($state[2][$parent->getName()] ?? []) !== []) {
                    throw new LogicException('Los atributos o relaciones dinámicas requieren revisión.');
                }
            }
            $defaults = $reflection->getDefaultProperties();
            if (($defaults['connection'] ?? null) !== null || ($defaults['dispatchesEvents'] ?? []) !== []
                || ($defaults['observables'] ?? []) !== [] || ($defaults['with'] ?? []) !== []
                || ($defaults['touches'] ?? []) !== []) {
                throw new LogicException('La configuración del modelo requiere revisión antes del calendario.');
            }
        }
    }

    private function assertDispatcher(?object $dispatcher): void
    {
        if ($dispatcher === null || $dispatcher::class !== Dispatcher::class) {
            throw new LogicException('El dispatcher requiere revisión antes del calendario.');
        }
    }

    /** Contract only: the future writer must supply PDO's actual affected rows. */
    public function assertAffectedRows(int $affected, array $authorizedIds): void
    {
        if (count(array_unique($authorizedIds, SORT_REGULAR)) !== count($authorizedIds)
            || $affected !== count($authorizedIds)) {
            throw new LogicException('La persistencia del calendario no coincide con el conjunto autorizado.');
        }
    }

    public function assertRoundDeleted(Round $round, ?bool $result, int $affected): void
    {
        if ($result !== true || $round->exists || $affected !== 1) {
            throw new LogicException('No se ha confirmado la eliminación de la ronda.');
        }
    }

    /** Check both Eloquent flags and the actual row on the pinned unit. */
    public function assertInserted(CompetitionTransactionContext $tx, Round|GameMatch $model): void
    {
        $tx->assertActive();
        if (! in_array($model::class, [Round::class, GameMatch::class], true)
            || $model->getConnection() !== $tx->connection || ! $model->exists || ! $model->wasRecentlyCreated
            || ! is_numeric($model->getKey()) || $model->getKey() < 1
            || ! $tx->connection->table($model->getTable())->where('id', $model->getKey())->exists()) {
            throw new LogicException('No se ha confirmado el alta del calendario.');
        }
    }
}
