<?php

declare(strict_types=1);

namespace Docuccino\Core\Packs;

/**
 * What only the running application can say about the names a pack uses. Core reads packs without knowing
 * the framework, or loading a class, itself.
 *
 * @internal
 */
interface PackHost
{
    /** A package's installed version, or null where it is not installed. */
    public function installedVersion(string $package): ?string;

    /** Whether the framework itself defines this rule, so no pack may restate it. */
    public function definesRule(string $rule): bool;

    /** Whether the project, the framework or the language declares this class, or an integration speaks for it, so that this pack of a package's may not. */
    public function reserves(string $class, PackFile $pack): bool;

    /** Whether a class of exactly this name can be loaded: one declared in another case is another name. */
    public function definesClass(string $class): bool;

    /** Why no entry for this rule class could ever be used, or null where one can. */
    public function unusableRule(string $class): ?string;

    /** Why no entry for this error class could ever be used, or null where one can. */
    public function unusableError(string $class): ?string;

    /** @return list<string> the names of the class's constructor parameters */
    public function parameters(string $class): array;
}
