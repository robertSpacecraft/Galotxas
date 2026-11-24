<?php

namespace App\Services\CompetitionHistory;

use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\Season;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Boot;
use Illuminate\Database\Eloquent\Attributes\Initialize;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;

/** Prepare the audited Eloquent graph before the protected root, never inside it. */
final class AncestorDeletionPrerequisites
{
    public function __construct(private readonly CategoryDeletionPrerequisites $categories) {}

    public function assertSupported(): void
    {
        $models = [Season::class, Championship::class, Category::class, CategoryOfficialResult::class];
        $this->categories->assertSupported();
        $this->assertModels($models);
        foreach ($models as $model) {
            new $model;
        }
        // Boot must not install callbacks that the first check could not see.
        $this->assertModels($models);
        $this->categories->assertSupported();
    }

    private function assertModels(array $models): void
    {
        $dispatcher = Model::getEventDispatcher();
        if ($dispatcher === null || ! method_exists($dispatcher, 'getListeners')) {
            throw new LogicException('El dispatcher requiere revisión antes del borrado ancestral.');
        }
        $callbacks = (static function (): array {
            return self::$bootedCallbacks;
        })->bindTo(null, Model::class)();
        foreach ($models as $model) {
            foreach (['booting', 'booted', 'retrieved', 'deleting', 'deleted'] as $event) {
                if ($dispatcher->getListeners("eloquent.{$event}: {$model}") !== []) {
                    throw new LogicException('Los eventos de modelo requieren revisión antes del borrado ancestral.');
                }
            }
            foreach ($callbacks[$model] ?? [] as $callback) {
                // Laravel itself retains its HasEvents observer-discovery
                // closure after boot. Only that exact framework site is known.
                $framework = new ReflectionMethod(Model::class, 'bootHasEvents');
                $reflection = $callback instanceof Closure ? new ReflectionFunction($callback) : null;
                if ($reflection === null || $reflection->getFileName() !== $framework->getFileName()
                    || $reflection->getStartLine() < $framework->getStartLine() || $reflection->getEndLine() > $framework->getEndLine()) {
                    throw new LogicException('Los callbacks de boot requieren revisión antes del borrado ancestral.');
                }
            }
            $class = new ReflectionClass($model);
            if ($class->getAttributes() !== [] || ($class->getDefaultProperties()['dispatchesEvents'] ?? []) !== []
                || (Model::getAllGlobalScopes()[$model] ?? []) !== []) {
                throw new LogicException('Los atributos de modelo requieren revisión antes del borrado ancestral.');
            }
            foreach ($class->getMethods() as $method) {
                if ((str_starts_with($method->getName(), 'boot') || str_starts_with($method->getName(), 'initialize'))
                    && $method->getDeclaringClass()->getName() !== Model::class) {
                    throw new LogicException('Los métodos de arranque requieren revisión antes del borrado ancestral.');
                }
                if ($method->getAttributes(Boot::class) !== []
                    || $method->getAttributes(Initialize::class) !== []) {
                    throw new LogicException('Los atributos de arranque requieren revisión antes del borrado ancestral.');
                }
            }
            // These four concrete models currently use only Model's empty boot
            // hooks and HasFactory. New executable hooks require another audit.
            foreach (['__construct', 'bootIfNotBooted', 'booting', 'boot', 'bootTraits', 'booted', 'initializeTraits'] as $method) {
                if ((new ReflectionMethod($model, $method))->getDeclaringClass()->getName() !== Model::class) {
                    throw new LogicException('El arranque de modelo requiere revisión antes del borrado ancestral.');
                }
            }
            $extraTraits = array_diff(class_uses_recursive($model), class_uses_recursive(Model::class), [HasFactory::class]);
            if ($extraTraits !== []) {
                throw new LogicException('Los traits de modelo requieren revisión antes del borrado ancestral.');
            }
        }
    }
}
