<?php

declare(strict_types=1);

namespace Docuccino\Inference\PhpStan\Metadata;

use Docuccino\Core\Extensions\Schema\DeclarationFiles;
use Docuccino\Core\Extensions\Schema\EnumReflection;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\ClassRef;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\EnumT;
use Docuccino\Core\Inference\DType\IntersectionT;
use Docuccino\Core\Inference\DType\LiteralT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\TypeGrammar\DocBlockReader;
use Docuccino\Core\TypeGrammar\ImportContext;
use Docuccino\Core\TypeGrammar\TypeStringParser;
use ReflectionClass;
use ReflectionProperty;

/**
 * Builds {@see ClassMetadata} from native reflection plus docblocks — no analysis scope needed. Class-level
 * `@property`/`@property-read` tags count as extra properties, typed through the shared
 * {@see TypeStringParser}: that ide-helper convention is what gives an Eloquent model's magic attributes
 * (which declare no PHP property at all) a typed column universe. A native public property wins over a
 * same-named tag. A property its class fixes to one value is typed as that literal, and one its constructor
 * may leave unassigned says so ({@see ConstructorInitialisation}). Memoised per class per
 * run, and total — an unresolvable class yields empty but well-formed metadata.
 *
 * @internal
 */
final class ClassMetadataFactory
{
    /** @var array<string, ClassMetadata> */
    private array $cache = [];

    /** @var array<string, ImportContext> file → its imports, parsed at most once. */
    private array $imports = [];

    /** @var array<string, array<string, array{type: string, description: ?string}>> class → its constructor tags. */
    private array $params = [];

    /** @var array<string, array{values: array<string, LiteralT>, files: list<string>}> */
    private array $exact = [];

    public function __construct(
        private readonly DocBlockReader $docBlocks = new DocBlockReader,
        private readonly NativeTypeMapper $typeMapper = new NativeTypeMapper,
        private readonly TypeStringParser $typeStrings = new TypeStringParser,
        private readonly FixedPropertyValues $fixedValues = new FixedPropertyValues,
        // Absent, every property's initialisation goes unanswered, which the schema reads as "not proved".
        private readonly ?ConstructorInitialisation $initialisation = null,
    ) {}

    public function forClass(ClassRef $class): ClassMetadata
    {
        if (isset($this->cache[$class->fqcn])) {
            return $this->cache[$class->fqcn];
        }

        return $this->cache[$class->fqcn] = $this->build($class->fqcn);
    }

    /**
     * The value each public member holds on an instance built as exactly this class, as one built by its
     * name is: what {@see FixedPropertyValues} pins with the class's finality set aside, read against the
     * same declared type the class's metadata is. With the files a value was copied out of beyond the
     * class's own hierarchy.
     *
     * @return array{values: array<string, LiteralT>, files: list<string>}
     */
    public function exactValues(string $fqcn): array
    {
        if (isset($this->exact[$fqcn])) {
            return $this->exact[$fqcn];
        }

        if (! class_exists($fqcn)) {
            return $this->exact[$fqcn] = ['values' => [], 'files' => []];
        }

        $values = [];
        $files = [];
        $reflection = new ReflectionClass($fqcn);
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $docComment = $property->getDocComment();
            $fixed = $this->fixedValues->of($reflection, $property, $this->propertyType($property, $docComment === false ? null : $docComment), exact: true);
            if ($fixed !== null) {
                $values[$property->getName()] = $fixed['type'];
                $files = [...$files, ...$fixed['files']];
            }
        }

        return $this->exact[$fqcn] = ['values' => $values, 'files' => array_values(array_unique($files))];
    }

    private function build(string $fqcn): ClassMetadata
    {
        if (! class_exists($fqcn)) {
            return new ClassMetadata($fqcn);
        }

        $reflection = new ReflectionClass($fqcn);
        $file = $reflection->getFileName();
        $location = $file !== false ? new SourceLocation($file) : null;
        $properties = [];
        $seen = [];
        // Files a fixed value was copied out of, which the class's own hierarchy does not cover.
        $copied = [];
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $docComment = $property->getDocComment();
            $docComment = $docComment === false ? null : $docComment;
            $type = $this->propertyType($property, $docComment);
            $fixed = $this->fixedValues->of($reflection, $property, $type);
            if ($fixed !== null) {
                $type = $fixed['type'];
                $copied = [...$copied, ...$fixed['files']];
            }
            $properties[] = new PropertyMetadata(
                name: $property->getName(),
                type: $type,
                summary: $this->docBlocks->summary($docComment),
                example: $this->docBlocks->example($docComment),
                // An inherited property is declared elsewhere, and pointing at the subject's file would
                // send a reader to a line that says something else entirely.
                location: self::locate($property->getDeclaringClass()),
                initialised: $this->initialisation?->of($reflection, $property),
            );
            $seen[$property->getName()] = true;
        }

        $classDoc = $reflection->getDocComment();
        $classDocComment = $classDoc === false ? null : $classDoc;

        // Docblock columns for magic attributes. A native property of the same name is more precise, so it
        // isn't overwritten.
        foreach ($this->docBlocks->properties($classDocComment) as $name => $tag) {
            if (isset($seen[$name])) {
                continue;
            }
            $properties[] = new PropertyMetadata(
                name: $name,
                type: $this->typeStrings->parse($tag['type'], $this->importsOf($reflection, $reflection->getFileName())),
                summary: $tag['description'],
                location: $location,
            );
            $seen[$name] = true;
        }

        return new ClassMetadata(
            fqcn: $fqcn,
            properties: $properties,
            summary: $this->docBlocks->summary($classDocComment),
            dependencyFiles: self::dependencies($reflection, $properties, $copied),
        );
    }

    /**
     * Every file this metadata was assembled from, so a fragment built on it invalidates when any of
     * them is edited.
     *
     * The whole {@see DeclarationFiles} hierarchy counts, for the reasons stated there. An enum named in
     * a property type counts on top of it: its case names are COPIED into the metadata, so adding a case
     * changes this answer without moving any file the class itself occupies. A fixed value's enum or
     * constant ({@see FixedPropertyValues}) is copied the same way.
     *
     * @param  ReflectionClass<object>  $class
     * @param  list<PropertyMetadata>  $properties
     * @param  list<string>  $copied
     * @return list<string>
     */
    private static function dependencies(ReflectionClass $class, array $properties, array $copied): array
    {
        $files = array_fill_keys($copied, true);
        foreach (DeclarationFiles::forClass($class) as $file) {
            $files[$file] = true;
        }

        foreach ($properties as $property) {
            foreach (self::enumsIn($property->type->toArray()) as $enum) {
                $file = EnumReflection::file($enum);
                if ($file !== null) {
                    $files[$file] = true;
                }
            }
        }

        return array_keys($files);
    }

    /**
     * The enums a serialized type names, at any depth. Read off `toArray()` rather than the object
     * graph so a composite kind nobody thought of here cannot quietly hide one.
     *
     * @param  array<array-key, mixed>  $type
     * @return list<string>
     */
    private static function enumsIn(array $type): array
    {
        $found = [];
        if (($type['kind'] ?? null) === EnumT::KIND && is_string($type['fqcn'] ?? null)) {
            $found[] = $type['fqcn'];
        }

        foreach ($type as $value) {
            if (is_array($value)) {
                $found = [...$found, ...self::enumsIn($value)];
            }
        }

        return $found;
    }

    /** @param  ReflectionClass<object>  $class */
    private static function locate(ReflectionClass $class): ?SourceLocation
    {
        $file = $class->getFileName();

        return $file === false ? null : new SourceLocation($file);
    }

    /**
     * The declared type, refined by a docblock in the two places reflection cannot speak for itself: where
     * the reflected type is vague (bare `array`, `mixed`, undeclared) a docblock type REPLACES it, and only
     * if itself precise, so a native `string` is never second-guessed; where it is precise but generic-blind
     * (a bare `ClassT`) a docblock may only PARAMETERISE it, via {@see self::parameterise()}.
     */
    private function propertyType(ReflectionProperty $property, ?string $docComment): DType
    {
        $native = $this->typeMapper->map($property->getType(), $property->getDeclaringClass());
        $precise = self::precise($native);
        if ($precise && ! self::parameterisable($native)) {
            return $native;
        }

        $declaring = $property->getDeclaringClass();
        foreach ($this->writtenTypes($property, $docComment) as [$written, $file]) {
            $parsed = $this->typeStrings->parse($written, $this->importsOf($declaring, $file));
            $refined = $precise
                ? self::parameterise($native, $parsed)
                : (self::precise($parsed) ? $parsed : null);

            if ($refined !== null) {
                return $refined;
            }
        }

        return $native;
    }

    /**
     * The docblock types that may speak for a property, most authoritative first. A promoted constructor
     * property may be documented in the constructor's `@param` or in its own `@var`, so both count and the
     * `@param` wins; a plain property has only its `@var`. Each comes with the file it is written in, a trait's for
     * what a trait supplies.
     *
     * @return list<array{string, string|false|null}>
     */
    private function writtenTypes(ReflectionProperty $property, ?string $docComment): array
    {
        $written = [];

        if ($property->isPromoted()) {
            $class = $property->getDeclaringClass();
            $param = $this->constructorParams($class)[$property->getName()]['type'] ?? null;
            if ($param !== null) {
                $written[] = [$param, $class->getConstructor()?->getFileName()];
            }
        }

        $var = $this->docBlocks->varType($docComment);
        if ($var !== null) {
            $written[] = [$var, self::declarationOf($property->getDeclaringClass(), $property)->getFileName()];
        }

        return $written;
    }

    /**
     * A docblock parameterising a precise native type: for every bare `ClassT` the reflected type carries, the
     * type arguments the docblock states FOR THAT SAME CLASS are grafted on; null when it adds nothing.
     * One-directional on purpose — a docblock can supply the generics reflection has no syntax for and nothing
     * else, so it can neither swap the class nor add a nullability the declaration doesn't have.
     */
    private static function parameterise(DType $native, DType $written): ?DType
    {
        if ($native instanceof UnionT) {
            $members = [];
            $refined = false;
            foreach ($native->members as $member) {
                $parameterised = self::parameterise($member, $written);
                $refined = $refined || $parameterised !== null;
                $members[] = $parameterised ?? $member;
            }

            return $refined ? UnionT::of($members) : null;
        }

        if (! $native instanceof ClassT || $native->typeArgs !== []) {
            return null;
        }

        $args = self::typeArgsFor($written, $native->fqcn);

        return $args === null ? null : new ClassT($native->fqcn, $args);
    }

    /**
     * The type arguments a written type states for `$fqcn`, looking through a union or intersection it may
     * be wrapped in (`DataCollection<int, Factor>|null`), or null if it states none.
     *
     * @return ?list<DType>
     */
    private static function typeArgsFor(DType $written, string $fqcn): ?array
    {
        if ($written instanceof UnionT || $written instanceof IntersectionT) {
            foreach ($written->members as $member) {
                $args = self::typeArgsFor($member, $fqcn);
                if ($args !== null) {
                    return $args;
                }
            }

            return null;
        }

        return $written instanceof ClassT && $written->fqcn === $fqcn && $written->typeArgs !== []
            ? $written->typeArgs
            : null;
    }

    /** Whether a type has a bare, generic-less class anywhere in it for a docblock to parameterise. */
    private static function parameterisable(DType $type): bool
    {
        if ($type instanceof UnionT) {
            foreach ($type->members as $member) {
                if (self::parameterisable($member)) {
                    return true;
                }
            }

            return false;
        }

        return $type instanceof ClassT && $type->typeArgs === [];
    }

    /**
     * The declaring class's constructor `@param` tags, parsed once however many promoted properties read them.
     *
     * @param  ReflectionClass<object>  $class
     * @return array<string, array{type: string, description: ?string}>
     */
    private function constructorParams(ReflectionClass $class): array
    {
        $name = $class->getName();
        if (! isset($this->params[$name])) {
            $doc = $class->getConstructor()?->getDocComment();
            $this->params[$name] = $this->docBlocks->params($doc === false ? null : $doc);
        }

        return $this->params[$name];
    }

    /**
     * The trait a property is declared in, or its class where it is the class's own. PHP reports a trait's property as
     * the using class's, and a class repeating one with the very same docblock can't be told from it.
     *
     * @param  ReflectionClass<object>  $class
     * @return ReflectionClass<object>
     */
    private static function declarationOf(ReflectionClass $class, ReflectionProperty $property): ReflectionClass
    {
        foreach ($class->getTraits() as $trait) {
            if ($trait->hasProperty($property->getName()) && $trait->getProperty($property->getName())->getDocComment() === $property->getDocComment()) {
                return self::declarationOf($trait, $property);
            }
        }

        return $class;
    }

    /**
     * No file (an internal or eval'd class) resolves to no imports, which {@see ImportContext::forFile()} already does.
     *
     * @param  ReflectionClass<object>  $class  what `self` names
     */
    private function importsOf(ReflectionClass $class, string|false|null $file): ImportContext
    {
        $imports = $this->imports[(string) $file] ??= ImportContext::forFile($file ?: null);

        return $imports->within($class);
    }

    /** Whether a type says something concrete: an `UnknownT`, anywhere in a union, means it doesn't. */
    private static function precise(DType $type): bool
    {
        if ($type instanceof UnionT) {
            foreach ($type->members as $member) {
                if (! self::precise($member)) {
                    return false;
                }
            }

            return true;
        }

        return ! $type instanceof UnknownT;
    }
}
