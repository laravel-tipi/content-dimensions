<?php

declare(strict_types=1);

namespace Tipi\ContentDimensions\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Tipi\ContentDimensions\Contracts\DimensionalModel;
use Tipi\ContentDimensions\Coordinate;
use Tipi\ContentDimensions\DimensionRegistry;
use Tipi\ContentDimensions\Exceptions\DimensionNotFoundException;
use Tipi\ContentDimensions\Exceptions\InvalidCoordinateException;

/**
 * Validates the shape of a payload for fillDimensionalValues():
 * coordinate key => attribute => value.
 *
 *     'values' => ['required', new DimensionalValues(Wine::class)],
 *     'values.*.bottle_name' => ['nullable', 'string', 'max:255'],
 *
 * Keys must be canonical coordinate keys of registered dimensions whose
 * values the dimensions accept, attributes must be dimensional and vary by
 * exactly the key's dimensions. Validate the values themselves with
 * ordinary wildcard rules. Who may edit which coordinate is for policies.
 */
final readonly class DimensionalValues implements ValidationRule
{
    /**
     * @param  class-string<Model&DimensionalModel>  $model
     */
    public function __construct(
        private string $model,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            $fail('The :attribute field must be a list of values keyed by coordinate.');

            return;
        }

        $registry = app(DimensionRegistry::class);
        $dimensions = $registry->model($this->model);

        foreach ($value as $key => $values) {
            $key = (string) $key;

            try {
                $coordinate = $registry->coordinate(Coordinate::fromKey($key));
            } catch (InvalidCoordinateException|DimensionNotFoundException) {
                $fail("The :attribute field contains an invalid coordinate [{$key}].");

                continue;
            }

            if (! is_array($values)) {
                $fail("The :attribute field must contain a list of values for coordinate [{$key}].");

                continue;
            }

            foreach (array_keys($values) as $name) {
                $name = (string) $name;

                if (! $dimensions->isDimensional($name)) {
                    $fail("The :attribute field contains an attribute [{$name}] that does not vary by any dimension.");
                } elseif (! $dimensions->isCoordinateOf($name, $coordinate)) {
                    $fail("The :attribute field cannot store [{$name}] at coordinate [{$key}].");
                }
            }
        }
    }
}
