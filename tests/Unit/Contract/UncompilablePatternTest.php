<?php

declare(strict_types=1);

use Docuccino\Core\Contract\ContractChecker;
use Docuccino\Core\Contract\ContractIndex;
use Docuccino\Core\Contract\SchemaCheck;
use Opis\JsonSchema\Exceptions\InvalidKeywordException;

/**
 * What an attribute or an overlay writes is published as it stands, so a pattern can reach a check that PCRE
 * cannot compile, `\u0041` being valid ECMA-262. This records what happens then rather than what should.
 */
it('throws the validator\'s own error out of the schema check', function (): void {
    $check = new SchemaCheck(reachableDefsDocument(['$ref' => '#/components/schemas/Leaf'], ['Leaf' => ['type' => 'string', 'pattern' => '^\u0041$']]));

    expect(fn () => $check->check('A', reachableDefsSubject(), 'the body'))
        ->toThrow(InvalidKeywordException::class, 'pattern value must be a valid regex');
});

it('fails a contract assertion with that error, and names where the schema is', function (): void {
    $index = ContractIndex::fromArray(['openapi' => '3.2.0', 'paths' => ['/codes' => ['get' => ['responses' => [
        '200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['type' => 'string', 'pattern' => '^\u0041$']]]],
    ]]]]]);
    $violations = (new ContractChecker($index))->check(contractExchange('GET', '/codes', responseBody: '"A"'))->response->violations;

    expect($violations)->toHaveCount(1)
        ->and($violations[0]->message)->toBe('could not be checked against the contract: pattern value must be a valid regex')
        ->and($violations[0]->schemaPointer)->toBe('/paths/~1codes/get/responses/200/content/application~1json/schema');
});
