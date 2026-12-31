<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Support;

use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use PHPStan\PhpDoc\Tag\MixinTag;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Type;

/**
 * The files of the models a resource is written around, as its `@mixin` and its `@property … $resource` name
 * them. What `$this->name` and `whenLoaded('author')` are, null or not, is written there and not in the resource.
 *
 * @internal
 */
final class WrappedModelFiles
{
    private const JSON_RESOURCE = 'Illuminate\\Http\\Resources\\Json\\JsonResource';

    /** @var array<string, list<string>> */
    private array $files = [];

    public function __construct(
        private readonly ReflectionProvider $reflection,
        private readonly ProjectFilter $project,
    ) {}

    /** @return list<string> */
    public function of(?string $class): array
    {
        return $class === null ? [] : $this->files[$class] ??= $this->read($class);
    }

    /** @return list<string> */
    private function read(string $class): array
    {
        $resource = $this->reflection->hasClass($class) ? $this->reflection->getClass($class) : null;
        if ($resource === null || ! $resource->is(self::JSON_RESOURCE)) {
            return [];
        }

        $files = [];
        foreach ([$resource, ...$resource->getParents()] as $declaring) {
            foreach (self::named($declaring) as $model) {
                if ($this->reflection->hasClass($model)) {
                    foreach ([$model, ...$this->related($this->reflection->getClass($model))] as $read) {
                        array_push($files, ...DeclarationFiles::forClass($this->reflection->getClass($read)->getNativeReflection()));
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($files, $this->project->isProjectFile(...))));
    }

    /** @return array<string> the models its relations give, whose attributes a callback of `whenLoaded()` reads */
    private function related(ClassReflection $model): array
    {
        $related = [];
        foreach ($model->getNativeReflection()->getMethods() as $method) {
            if ($this->project->isProjectFile((string) $method->getFileName())) {
                array_push($related, ...$model->getNativeMethod($method->getName())->getVariants()[0]->getReturnType()->getReferencedClasses());
            }
        }

        return array_filter(array_unique($related), $this->reflection->hasClass(...));
    }

    /** @return list<string> */
    private static function named(ClassReflection $resource): array
    {
        $types = array_map(static fn (MixinTag $mixin): Type => $mixin->getType(), $resource->getMixinTags());
        $property = $resource->getPropertyTags()['resource'] ?? null;
        if ($property !== null) {
            $types[] = $property->getReadableType();
        }
        if ($resource->hasNativeProperty('resource')) {
            $types[] = $resource->getNativeProperty('resource')->getReadableType();
        }

        return array_merge(...array_values(array_map(static fn (?Type $type): array => $type?->getObjectClassNames() ?? [], $types)));
    }
}
