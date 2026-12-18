<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Union;

use function count;
use function is_int;
use function strtolower;
use function strtoupper;

use const CASE_LOWER;

/**
 * @internal
 */
final class ArrayChangeKeyCaseReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['array_change_key_case'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if (!$statements_source instanceof StatementsAnalyzer || $call_args === [] || count($call_args) > 2) {
            return null;
        }
        foreach ($call_args as $call_arg) {
            if ($call_arg->unpack || $call_arg->name) {
                return null;
            }
        }

        $array_type = $statements_source->node_data->getType($call_args[0]->value);
        if (!$array_type || !$array_type->isArray()) {
            return null;
        }

        // both cases are possible when it's not known which one is used
        $cases = [true, false];
        if (!isset($call_args[1])) {
            $cases = [true];
        } elseif (($case_type = $statements_source->node_data->getType($call_args[1]->value))
            && $case_type->isSingleIntLiteral()
        ) {
            $cases = [$case_type->getSingleIntLiteral()->value === CASE_LOWER];
        }

        $array = $array_type->getArray();

        if ($array instanceof TKeyedArray) {
            $properties = [];
            $string_fallback = $array->fallback_params && $array->fallback_params[0]->hasString()
                ? $array->fallback_params[1]
                : null;

            foreach ($array->properties as $key => $type) {
                if (is_int($key)) {
                    $properties[$key] = $type;
                    continue;
                }

                // an unknown key can only differ by its case
                if ($string_fallback) {
                    $type = Type::combineUnionTypes($type, $string_fallback)
                        ->setPossiblyUndefined($type->possibly_undefined);
                }

                $new_keys = self::changeCase($key, $cases);
                foreach ($new_keys as $new_key) {
                    $new_type = count($new_keys) > 1 ? $type->setPossiblyUndefined(true) : $type;
                    if (isset($properties[$new_key])) {
                        // the order of the keys isn't known, so any of them can be the last one
                        $possibly_undefined = $properties[$new_key]->possibly_undefined
                            && $new_type->possibly_undefined;
                        $new_type = Type::combineUnionTypes($properties[$new_key], $new_type)
                            ->setPossiblyUndefined($possibly_undefined);
                    }
                    $properties[$new_key] = $new_type;
                }
            }

            return new Union([TKeyedArray::make($properties, null, $array->fallback_params, $array->is_list)]);
        }

        if (!$array instanceof TArray || $array->isEmptyArray()) {
            return null;
        }

        $has_literal_key = false;
        $key_types = [];
        foreach ($array->type_params[0]->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString) {
                $key_types[] = $atomic_type;
                continue;
            }

            $has_literal_key = true;
            foreach (self::changeCase($atomic_type->value, $cases) as $new_key) {
                $key_types[] = Type::getAtomicStringFromLiteral($new_key);
            }
        }

        if (!$has_literal_key) {
            return null;
        }

        $type_params = [new Union($key_types), $array->type_params[1]];

        return new Union([
            $array instanceof TNonEmptyArray ? new TNonEmptyArray($type_params) : new TArray($type_params),
        ]);
    }

    /**
     * @param non-empty-list<bool> $lower_cases
     * @return non-empty-list<string>
     * @psalm-pure
     */
    private static function changeCase(string $key, array $lower_cases): array
    {
        $keys = [];
        foreach ($lower_cases as $lower_case) {
            $new_key = $lower_case ? strtolower($key) : strtoupper($key);
            if ($keys !== [$new_key]) {
                $keys[] = $new_key;
            }
        }

        return $keys;
    }
}
