<?php

declare(strict_types=1);

namespace Docuccino\Core\Extensions\Ordering;

use Docuccino\Core\Diagnostics\Diagnostic;
use Docuccino\Core\Diagnostics\Severity;
use Docuccino\Core\Extensions\BuiltIn\ReferencedSchemaDescriptions;
use Docuccino\Core\Extensions\BuiltIn\SharedErrorResponses;
use Docuccino\Core\Extensions\Contracts\DocumentTransformer;
use Docuccino\Core\Provenance\ClassNames;
use Docuccino\Core\Versioning\ApiVersionTransformer;
use ReflectionClass;

/**
 * The one place the document transformers of an application run: together, once errors are shared and before an older
 * version of the API is made. So each works on the newest shape, whatever version the document is, and no transformer
 * can come between two of Docuccino's own. `#[ExtensionOrder]` still orders an application's among themselves.
 *
 * @internal
 */
final class TransformerOrder
{
    /** What an application's transformers find done. */
    private const array FIRST = [SharedErrorResponses::class, ReferencedSchemaDescriptions::class];

    /**
     * @param  list<DocumentTransformer>  $builtIn
     * @param  list<DocumentTransformer>  $own  those of the application and of the packages it installed
     * @return list<DocumentTransformer>
     */
    public static function arrange(array $builtIn, array $own): array
    {
        $sorter = new ExtensionSorter;
        $first = $then = [];
        foreach ($sorter->sort($builtIn) as $transformer) {
            if (in_array($transformer::class, self::FIRST, true)) {
                $first[] = $transformer;
            } else {
                $then[] = $transformer;
            }
        }

        return [...$first, ...$sorter->sort($own), ...$then];
    }

    /**
     * One report for each of an application's transformers with an order that does not hold in that place: before one of
     * the first two, after any later one, or with a priority that would put it after the older version is made.
     *
     * @param  list<DocumentTransformer>  $builtIn
     * @param  list<DocumentTransformer>  $own
     * @return list<Diagnostic>
     */
    public static function unheeded(array $builtIn, array $own): array
    {
        $builtIn = array_map(static fn (DocumentTransformer $transformer): string => $transformer::class, $builtIn);
        $reported = [];
        foreach ($own as $transformer) {
            $order = (new ReflectionClass($transformer))->getAttributes(ExtensionOrder::class)[0] ?? null;
            if ($order !== null && self::isBroken($transformer::class, $order->newInstance(), $builtIn)) {
                $class = ClassNames::publishable($transformer::class);
                $reported[$class] = new Diagnostic(
                    severity: Severity::Warning,
                    code: 'extension.order-unheeded',
                    message: sprintf(
                        'The #[ExtensionOrder] of %s does not hold. It runs where every transformer of an application does: after errors are shared and before an older version of the API is made.',
                        $class,
                    ),
                    help: 'Check what it makes of the document there. Then take out what does not hold: the name of a transformer of Docuccino\'s, or a priority of -100 or lower. To change an error response before equal ones are shared, write an ErrorResponseFinalizer.',
                );
            }
        }

        return array_values($reported);
    }

    /**
     * Whether an order it states no longer holds. A priority above ours moved it too, but says only what it is above, so
     * nothing it states is untrue.
     *
     * @param  list<class-string>  $builtIn
     */
    private static function isBroken(string $class, ExtensionOrder $order, array $builtIn): bool
    {
        if (array_intersect($order->before, self::FIRST) !== [] || array_intersect($order->after, array_diff($builtIn, self::FIRST)) !== []) {
            return true;
        }

        // The version is made at LATE, where the name decides.
        $ranAfterVersioning = $order->priority < Priorities::LATE
            || ($order->priority === Priorities::LATE && strcmp($class, ApiVersionTransformer::class) > 0);

        return $ranAfterVersioning && ! in_array(ApiVersionTransformer::class, $order->before, true);
    }
}
