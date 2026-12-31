<?php

declare(strict_types=1);

use Docuccino\Core\Extensions\Validation\RequestSchemaBuilder;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Core\Packs\PackRules;

/*
 * What a pack adds to a field its other rules have already described: never less than they say, and never a
 * limit both sides do not hold.
 */
beforeEach(function (): void {
    // [the field's schema, the messages raised]
    $this->apply = function (array $schema, array $standing, ?ValidationRule $rule = null): array {
        $rules = new PackRules(['App\Rule' => ['pack' => 'p', 'label' => 'p.yaml', 'project' => true, 'entry' => ['schema' => $schema]]]);
        $builder = new RequestSchemaBuilder;
        $field = $builder->field('f');
        foreach ($standing as $keyword => $value) {
            $field->set($keyword, $value);
        }
        $context = schemaConverter();
        $rules->apply($rule ?? new ValidationRule('App\Rule'), $field, $context);

        return [$builder->build($context->representation())['properties']['f'], array_map(static fn ($d): string => $d->message, $context->components()->diagnostics())];
    };
});

it('joins each keyword with the one standing', function (array $standing, array $pack, array $expected): void {
    [$schema, $messages] = ($this->apply)($pack, $standing);

    expect($schema)->toEqual($expected)->and($messages)->toBe([]);
})->with([
    'nothing standing' => [[], ['type' => 'string'], ['type' => 'string']],
    'an upper limit tightened' => [['maxLength' => 40], ['maxLength' => 34], ['maxLength' => 34]],
    'an upper limit left' => [['maxLength' => 30], ['maxLength' => 34], ['maxLength' => 30]],
    'a lower limit tightened' => [['minimum' => 1], ['minimum' => 5], ['minimum' => 5]],
    'a lower limit left' => [['exclusiveMinimum' => 9], ['exclusiveMinimum' => 5], ['exclusiveMinimum' => 9]],
    'a second pattern, left out' => [['pattern' => 'a'], ['pattern' => 'b'], ['pattern' => 'a']],
    'a second format, left out' => [['format' => 'email'], ['format' => 'x'], ['format' => 'email']],
    'a second list, left out' => [['enum' => ['a', 'b']], ['enum' => ['b']], ['enum' => ['a', 'b']]],
    'an integer among numbers' => [['type' => 'integer'], ['type' => 'number'], ['type' => 'integer']],
    'numbers narrowed to integers' => [['type' => 'number'], ['type' => 'integer'], ['type' => 'integer']],
    'the types both admit' => [['type' => ['string', 'integer']], ['type' => ['integer', 'boolean']], ['type' => 'integer']],
]);

it('applies nothing of an entry at odds with the field, and says why', function (array $standing, array $pack, array $arguments, string $says): void {
    [$schema, $messages] = ($this->apply)($pack, $standing, new ValidationRule('App\Rule', arguments: $arguments));

    expect($schema)->toEqual($standing)
        ->and($messages)->toHaveCount(1)
        ->and($messages[0])->toStartWith('Pack p.yaml says what App\Rule means, but not for the field "f": ')
        ->and($messages[0])->toContain($says);
})->with([
    'another type' => [['type' => 'integer'], ['type' => 'string', 'maxLength' => 3], [], 'it says the value is string, and the field\'s other rules say integer'],
    'limits an argument turns round' => [['type' => 'string'], ['minLength' => 5, 'maxLength' => ['$arg' => 'max']], ['max' => 3], 'its minLength would be above its maxLength'],
    'an argument not read' => [['type' => 'string'], ['format' => 'x', 'maximum' => ['$arg' => 'max']], [], 'maximum needs the argument $max, which could not be read as a number'],
    'a fraction for a size' => [['type' => 'array'], ['minItems' => ['$arg' => 'n']], ['n' => 1.5], 'a whole number from 0'],
    'a switch for a number' => [['type' => 'number'], ['minimum' => ['$arg' => 'n']], ['n' => true], 'a number'],
    'one value for a list' => [['type' => 'string'], ['enum' => ['$arg' => 'n']], ['n' => 'a'], 'a list of values'],
    'an empty list' => [['type' => 'string'], ['enum' => ['$arg' => 'n']], ['n' => []], 'a list of values'],
]);

it('answers for the rules it holds and no other', function (): void {
    $rules = new PackRules(['words' => ['pack' => 'p', 'label' => 'p.yaml', 'project' => true, 'entry' => ['schema' => []]]]);

    expect($rules->handledRuleNames())->toBe(['words'])
        ->and($rules->supports(new ValidationRule('words')))->toBeTrue()
        ->and($rules->supports(new ValidationRule('other')))->toBeFalse();
});
