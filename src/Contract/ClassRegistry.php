<?php

declare(strict_types=1);

namespace PHPVerify\Contract;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPVerify\Analysis\Data\ClassModelData;
use PHPVerify\Analysis\Data\PropertyModelData;
use PHPVerify\Analysis\Enum\VisibilityEnum;
use PHPVerify\Analysis\Exception\UnsupportedException;
use PHPVerify\Analysis\Type\ClassModelsInterface;
use PHPVerify\Analysis\Type\EnumType;
use PHPVerify\Analysis\Type\ObjectType;
use PHPVerify\Analysis\Type\TypeInterface;
use PHPVerify\Contract\PhpDoc\PhpDocReader;

/**
 * The classes declared in the analysed source, and the models of those whose objects can be verified.
 *
 * Only final classes are modelled: a subclass the analysis never sees could otherwise override methods, add
 * property hooks or a destructor. Calls on their objects bind statically, so no closed-world assumption is made.
 */
class ClassRegistry implements ClassModelsInterface
{
    /** @var array<string, Stmt\Class_|null> */
    private array $declarations = [];

    /** @var array<int, string> */
    private array $classOfMethod = [];

    /** @var array<string, array<string, true>> */
    private array $classesByMethod = [];

    /** @var array<string, int> */
    private array $ids = [];

    /** @var array<string, Stmt\Interface_|null> */
    private array $interfaces = [];

    /** @var array<string, ClassModelData|UnsupportedException> */
    private array $models = [];

    private readonly TypeMapper $types;

    private readonly EnumRegistry $enums;

    /**
     * @param list<Node> $nodes Name-resolved top-level nodes of the source.
     * @param TypeMapper $types Maps declared property types; object types resolve against this registry.
     * @param PhpDocReader $documentation Reads `@var` types refining array properties.
     * @param ContractReader|null $contracts Reads class invariants; null reads none, so none is assumed or enforced.
     * @param EnumRegistry|null $enums Enums of the source; null indexes $nodes.
     */
    public function __construct(array $nodes, TypeMapper $types = new TypeMapper(), private readonly PhpDocReader $documentation = new PhpDocReader(), private readonly ?ContractReader $contracts = null, ?EnumRegistry $enums = null)
    {
        $this->enums = $enums ?? new EnumRegistry($nodes);
        $this->types = $types->withEnums($this->enums)->withClasses($this);
        foreach ($nodes as $node) {
            $this->index($node);
        }
    }

    /**
     * Tells whether the source declares any class or enum, so that analyses need a heap to call their methods.
     *
     * @return bool True when some class or enum is declared.
     */
    public function hasClasses(): bool
    {
        return $this->declarations !== [] || !$this->enums->isEmpty();
    }

    /**
     * Returns the enums of the source.
     *
     * @return EnumRegistry Enums, which property types may name.
     */
    public function enums(): EnumRegistry
    {
        return $this->enums;
    }

    /**
     * Returns the exception classes of the source, which are modelled by their class alone.
     *
     * @return ThrowableRegistry Exception classes sharing this registry's declarations.
     */
    public function throwables(): ThrowableRegistry
    {
        return new ThrowableRegistry($this->declarations);
    }

    /** @inheritDoc */
    public function model(string $key): ClassModelData
    {
        $model = $this->models[$key] ??= $this->build($key);

        return $model instanceof UnsupportedException ? throw new UnsupportedException($model->getMessage(), previous: $model) : $model;
    }

    /** @inheritDoc */
    public function objectType(Name $name): ObjectType
    {
        $key = $name->toLowerString();
        $declaration = $this->declarations[$key] ?? null;
        $reason = match (true) {
            $name->isSpecialClassName() => "the relative class name {$name->toString()} is not supported",
            array_key_exists($key, $this->interfaces) => 'interface types are not supported, since implementations outside the analysed source could break their contracts',
            !array_key_exists($key, $this->declarations) => 'only final classes declared in the analysed source are supported',
            $declaration === null => 'the class is declared more than once',
            default => $this->unsupportedDeclaration($declaration),
        };

        return $reason === null && $declaration !== null
            ? new ObjectType($key, $this->className($declaration), $this)
            : throw new UnsupportedException("Unsupported class type {$name->toString()}: {$reason}.");
    }

    /**
     * Lists the constructors a function's verification may rely on: those of the classes its signature names, its
     * receiver has or it creates, and of the classes their properties hold, so that callers can verify them first.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<Stmt\ClassMethod> Constructors of supported classes.
     */
    public function constructorsUsedBy(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $constructors = array_map(static fn (ClassModelData $model): ?Stmt\ClassMethod => $model->method('__construct'), $this->reachableFrom($this->classesNamedBy($function)));

        return array_values(array_filter($constructors, static fn (?Stmt\ClassMethod $constructor): bool => $constructor !== null && $constructor !== $function));
    }

    /**
     * Lists the supported classes whose objects a function may handle: those it names, those in the signatures of
     * its callees, and those their properties hold.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @param list<Stmt\Function_|Stmt\ClassMethod> $callees Functions and methods it may call.
     * @return list<ClassModelData> Models of the classes.
     */
    public function modelsUsedBy(Stmt\Function_|Stmt\ClassMethod $function, array $callees): array
    {
        $named = (new NodeFinder())->findInstanceOf([$function], Name::class);

        return $this->reachableFrom(array_merge(
            array_map(static fn (Name $name): string => $name->toLowerString(), $named),
            ...array_map($this->classesNamedBy(...), [$function, ...$callees]),
        ));
    }

    /**
     * Lists the classes a function's signature names, its receiver has or its body creates.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<string> Lower-case names, declared or not.
     */
    private function classesNamedBy(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $finder = new NodeFinder();
        $types = [...array_map(static fn (Node\Param $parameter): ?Node => $parameter->type, $function->params), $function->returnType];
        $names = $finder->findInstanceOf(array_values(array_filter($types)), Name::class);
        $created = array_map(static fn (Node\Expr\New_ $new): Node => $new->class, $finder->findInstanceOf($function->stmts ?? [], Node\Expr\New_::class));
        $classes = array_map(static fn (Name $name): string => $name->toLowerString(), array_values(array_filter([...$names, ...$created], static fn (Node $name): bool => $name instanceof Name)));
        $receiver = $function instanceof Stmt\ClassMethod && !$function->isStatic() ? $this->classDeclaring($function) : null;

        return $receiver === null ? $classes : [...$classes, $receiver];
    }

    /**
     * Lists the supported classes among names and those their properties hold, directly or through other objects.
     *
     * @param list<string> $pending Lower-case class names.
     * @return list<ClassModelData> Distinct models.
     */
    private function reachableFrom(array $pending): array
    {
        $models = [];
        $seen = [];
        while ($pending !== []) {
            $key = array_pop($pending);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $model = $this->supportedModel($key);
            $models = $model === null ? $models : [...$models, $model];
            foreach ($model?->properties ?? [] as $property) {
                $held = ObjectType::of($property->type);
                if ($held !== null) {
                    $pending[] = $held->key;
                }
            }
        }

        return $models;
    }

    /**
     * Lists the instance methods a function's calls may invoke: every method of a supported class with the name of
     * a method call in its body, and of enums, so that callers can verify them first.
     *
     * @param Stmt\Function_|Stmt\ClassMethod $function Function declaration.
     * @return list<Stmt\ClassMethod> Instance methods other than the function itself.
     */
    public function methodsCalledBy(Stmt\Function_|Stmt\ClassMethod $function): array
    {
        $calls = (new NodeFinder())->findInstanceOf($function->stmts ?? [], Node\Expr\MethodCall::class);
        $names = array_unique(array_map(static fn (Node\Expr\MethodCall $call): string => $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '', $calls));
        $methods = [];
        foreach ($names as $name) {
            foreach (array_keys($this->classesByMethod[$name] ?? []) as $key) {
                $method = $this->supportedModel($key)?->method($name);
                if ($method !== null && $method !== $function && !$method->isStatic()) {
                    $methods[] = $method;
                }
            }
            $methods = [...$methods, ...array_filter($this->enums->methodsNamed($name), static fn (Stmt\ClassMethod $method): bool => $method !== $function && !$method->isStatic())];
        }

        return array_values($methods);
    }

    /**
     * Returns the instance method a call on a value of a type invokes; supported classes and enums are final.
     *
     * @param TypeInterface $receiver Type of the receiver, looking through a nullable type.
     * @param string $name Method name in any case.
     * @return Stmt\ClassMethod|null Method, or null when the type has no such method that is not static or a constructor.
     * @throws UnsupportedException When objects of the receiver's class cannot be modelled.
     */
    public function instanceMethod(TypeInterface $receiver, string $name): ?Stmt\ClassMethod
    {
        $enum = EnumType::of($receiver);
        $method = $enum === null ? ObjectType::of($receiver)?->model()->method($name) : $this->enums->declaration($enum->model->key)?->getMethod($name);

        return $method === null || $method->isStatic() || SignatureReader::isConstructor($method) ? null : $method;
    }

    /**
     * Lists the models of every class whose objects can be modelled.
     *
     * @return list<ClassModelData> Supported classes in declaration order.
     */
    public function supportedModels(): array
    {
        return array_values(array_filter(array_map($this->supportedModel(...), array_keys($this->declarations))));
    }

    /**
     * Returns the class declaring a method.
     *
     * @param Stmt\ClassMethod $method Method declaration.
     * @return string|null Lower-case fully qualified class name, or null when no indexed class declares it.
     */
    private function classDeclaring(Stmt\ClassMethod $method): ?string
    {
        $class = $this->classOfMethod[spl_object_id($method)] ?? null;

        return $class === null || $this->declarations[$class] === null ? null : $class;
    }

    /**
     * Returns the model of a class when its objects can be modelled.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return ClassModelData|null Model, or null for undeclared or unsupported classes.
     */
    private function supportedModel(string $key): ?ClassModelData
    {
        try {
            return array_key_exists($key, $this->declarations) ? $this->model($key) : null;
        } catch (UnsupportedException) {
            return null;
        }
    }

    /**
     * Explains why objects of a class declaration cannot be modelled, judging the declaration alone.
     *
     * Override to admit or reject further class features.
     *
     * @param Stmt\Class_ $declaration Class declaration.
     * @return string|null Reason, or null when the declaration is supported.
     */
    protected function unsupportedDeclaration(Stmt\Class_ $declaration): ?string
    {
        $magic = array_values(array_filter(
            $declaration->getMethods(),
            fn (Stmt\ClassMethod $method): bool => str_starts_with($method->name->toString(), '__') && !in_array($method->name->toLowerString(), $this->supportedMagicMethods(), true),
        ));

        return match (true) {
            !$declaration->isFinal() || $declaration->isAbstract() => 'only final classes are supported, since unseen subclasses could change their behaviour',
            $declaration->extends !== null => 'class inheritance is not supported',
            $declaration->getTraitUses() !== [] => 'traits are not supported',
            $magic !== [] => "magic method {$magic[0]->name->toString()} is not supported",
            $this->declaresHooks($declaration) => 'property hooks are not supported',
            default => null,
        };
    }

    /**
     * Tells whether reading or writing a property of a class can run a hook, wherever the property is declared.
     *
     * @param Stmt\Class_ $declaration Class declaration.
     * @return bool True when an ordinary property or one promoted by the constructor declares a hook.
     */
    private function declaresHooks(Stmt\Class_ $declaration): bool
    {
        $declarations = [...$declaration->getProperties(), ...($declaration->getMethod('__construct')?->params ?? [])];

        return array_filter($declarations, static fn (Stmt\Property|Node\Param $property): bool => $property->hooks !== []) !== [];
    }

    /**
     * Lists the magic methods whose semantics the analysis models.
     *
     * @return list<string> Lower-case method names.
     */
    protected function supportedMagicMethods(): array
    {
        return ['__construct'];
    }

    /**
     * Builds the model of a declared class.
     *
     * @param string $key Lower-case fully qualified class name.
     * @return ClassModelData|UnsupportedException Model, or why its objects cannot be modelled.
     */
    private function build(string $key): ClassModelData|UnsupportedException
    {
        try {
            $declaration = $this->declarations[$key] ?? null;
            $type = $this->objectType(new Name\FullyQualified($declaration?->namespacedName?->toString() ?? $key));
            $methods = [];
            foreach ($declaration?->getMethods() ?? [] as $method) {
                $methods[$method->name->toLowerString()] = $method;
            }

            $declaration ??= throw new \LogicException('Missing declaration.');
            $properties = $this->properties($key, $declaration);
            $invariants = $this->contracts?->invariants($declaration) ?? [];
            array_map(fn (Node\Expr $invariant) => $this->assertInvariantSupported($invariant, $properties), $invariants);

            return new ClassModelData($key, $type->className, $this->ids[$key], $declaration, $properties, $methods, $invariants);
        } catch (UnsupportedException $exception) {
            return $exception;
        }
    }

    /**
     * Requires an invariant to read only `$this` and only properties no outside code changes and that hold no
     * objects, so that only the object's own methods can break it. Constants of an enum case it holds may be read.
     *
     * @param Node\Expr $invariant Invariant expression.
     * @param array<string, PropertyModelData> $properties Properties of the class.
     * @throws UnsupportedException For other variables, properties, calls of user code or `old()`.
     */
    protected function assertInvariantSupported(Node\Expr $invariant, array $properties): void
    {
        $finder = new NodeFinder();
        $variables = $finder->find([$invariant], static fn (Node $node): bool => $node instanceof Node\Expr\Variable && $node->name !== 'this');
        $calls = $finder->find([$invariant], static fn (Node $node): bool => $node instanceof Node\Expr\CallLike && !$node instanceof Node\Expr\FuncCall);
        $old = $finder->find([$invariant], static fn (Node $node): bool => $node instanceof Node\Expr\FuncCall && $node->name instanceof Name && $node->name->toLowerString() === 'phpverify\\old');
        $fetches = $finder->find([$invariant], static fn (Node $node): bool => $node instanceof Node\Expr\PropertyFetch || $node instanceof Node\Expr\NullsafePropertyFetch);
        $own = static fn (Node $fetch): ?PropertyModelData => $fetch instanceof Node\Expr\PropertyFetch && $fetch->var instanceof Node\Expr\Variable && $fetch->var->name === 'this' && $fetch->name instanceof Node\Identifier
            ? $properties[$fetch->name->toString()] ?? null
            : null;
        $unsupported = array_filter($fetches, static function (Node $fetch) use ($own): bool {
            $holder = $fetch instanceof Node\Expr\PropertyFetch ? $own($fetch->var) : null;
            if ($holder !== null && EnumType::of($holder->type) !== null) {
                return false;
            }
            $property = $own($fetch);

            return $property === null || $property->externallyMutable || ObjectType::of($property->type) !== null;
        });
        if ($variables !== [] || $calls !== [] || $old !== [] || $unsupported !== []) {
            throw new UnsupportedException('Unsupported invariant: it may read only private, protected or readonly properties of $this that hold no objects.');
        }
    }

    /**
     * Collects the instance properties of a class, including promoted constructor parameters.
     *
     * Static properties are not object state and are not modelled.
     *
     * @param string $key Lower-case fully qualified class name.
     * @param Stmt\Class_ $declaration Class declaration.
     * @return array<string, PropertyModelData> Properties by name.
     * @throws UnsupportedException For untyped, hooked or unsupported property types.
     */
    private function properties(string $key, Stmt\Class_ $declaration): array
    {
        $properties = [];
        foreach ($declaration->getProperties() as $group) {
            foreach ($group->isStatic() ? [] : $group->props as $item) {
                $properties[$item->name->toString()] = $this->property($key, $declaration, $item->name->toString(), $group->type, $group->getDocComment()?->getText(), $group, $item->default, false);
            }
        }
        foreach ($declaration->getMethod('__construct')?->params ?? [] as $parameter) {
            if ($parameter->isPromoted() && $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                $properties[$parameter->var->name] = $this->property($key, $declaration, $parameter->var->name, $parameter->type, $parameter->getDocComment()?->getText(), $parameter, null, true);
            }
        }

        return $properties;
    }

    /**
     * Builds the model of one property.
     *
     * @param string $key Lower-case fully qualified name of the declaring class.
     * @param Stmt\Class_ $declaration Declaring class.
     * @param string $name Property name.
     * @param Node|null $type Declared type.
     * @param string|null $doc Doc comment refining the type.
     * @param Stmt\Property|Node\Param $modifiers Declaration carrying the visibilities and `readonly`.
     * @param Node\Expr|null $default Default value.
     * @param bool $promoted Whether a constructor parameter declares it.
     * @return PropertyModelData Property model.
     * @throws UnsupportedException For untyped properties, unsupported types or a set visibility PHP rejects.
     */
    private function property(string $key, Stmt\Class_ $declaration, string $name, ?Node $type, ?string $doc, Stmt\Property|Node\Param $modifiers, ?Node\Expr $default, bool $promoted): PropertyModelData
    {
        $readonly = $modifiers->isReadonly() || $declaration->isReadonly();
        $visibility = VisibilityEnum::of($modifiers);
        $setVisibility = VisibilityEnum::ofWrites($modifiers, $readonly);
        if ($setVisibility->isWiderThan($visibility)) {
            throw new UnsupportedException("Unsupported property {$this->className($declaration)}::\${$name}: its visibility must not be weaker than its set visibility.");
        }

        $declared = $type === null
            ? throw new UnsupportedException("Unsupported untyped property {$this->className($declaration)}::\${$name}.")
            : $this->types->declared($type, $this->documentation->variables($doc)[$name] ?? $this->documentation->varType($doc));

        return new PropertyModelData(
            $name,
            $key,
            $this->ids[$key],
            $declared->type,
            $declared->refinements,
            $visibility,
            $setVisibility,
            $readonly,
            $default,
            $promoted,
        );
    }

    /**
     * Returns the fully qualified name of a class as declared.
     *
     * @param Stmt\Class_ $declaration Class declaration.
     * @return string Name.
     */
    private function className(Stmt\Class_ $declaration): string
    {
        return $declaration->namespacedName?->toString() ?? $declaration->name?->toString() ?? 'class@anonymous';
    }

    /**
     * Indexes the classes declared at top level or in namespaces; a name declared twice is ambiguous.
     *
     * @param Node $node Top-level node.
     */
    private function index(Node $node): void
    {
        match (true) {
            $node instanceof Stmt\Namespace_ => array_map($this->index(...), $node->stmts),
            $node instanceof Stmt\Class_ && $node->namespacedName !== null => $this->add($node->namespacedName->toLowerString(), $node),
            $node instanceof Stmt\Interface_ && $node->namespacedName !== null => $this->addInterface($node->namespacedName->toLowerString(), $node),
            default => null,
        };
    }

    /**
     * Records an interface declaration; one declared more than once is ambiguous.
     *
     * @param string $key Lower-case fully qualified interface name.
     * @param Stmt\Interface_ $declaration Interface declaration.
     */
    private function addInterface(string $key, Stmt\Interface_ $declaration): void
    {
        $this->interfaces[$key] = array_key_exists($key, $this->interfaces) ? null : $declaration;
    }

    /**
     * Lists the interface methods declared in the source that a method implements, through the interfaces its class or
     * enum implements and the interfaces they extend.
     *
     * @param Stmt\ClassMethod $method Method of a class or enum.
     * @return list<Stmt\ClassMethod> Interface methods of the same name.
     * @throws UnsupportedException When an interface is declared more than once, so that its contracts are not certain.
     */
    public function implemented(Stmt\ClassMethod $method): array
    {
        $class = $this->classDeclaring($method);
        $declaration = $class === null ? $this->enums->declarationOf($method) : $this->declarations[$class];
        $pending = array_map(static fn (Name $name): string => $name->toLowerString(), $declaration->implements ?? []);
        $seen = [];
        $methods = [];
        while ($pending !== []) {
            $key = array_pop($pending);
            if (isset($seen[$key]) || !array_key_exists($key, $this->interfaces)) {
                continue;
            }
            $interface = $this->interfaces[$key] ?? throw new UnsupportedException("Unsupported implementation: interface {$key} is declared more than once.");
            $seen[$key] = true;
            $abstract = $interface->getMethod($method->name->toString());
            $methods = $abstract === null ? $methods : [...$methods, $abstract];
            $pending = [...$pending, ...array_map(static fn (Name $name): string => $name->toLowerString(), $interface->extends)];
        }

        return $methods;
    }

    /**
     * Records a class declaration.
     *
     * @param string $key Lower-case fully qualified class name.
     * @param Stmt\Class_ $declaration Class declaration.
     */
    private function add(string $key, Stmt\Class_ $declaration): void
    {
        $this->declarations[$key] = array_key_exists($key, $this->declarations) ? null : $declaration;
        $this->ids[$key] ??= count($this->ids) + 1;
        foreach ($declaration->getMethods() as $method) {
            $this->classOfMethod[spl_object_id($method)] = $key;
            $this->classesByMethod[$method->name->toLowerString()][$key] = true;
        }
    }
}
