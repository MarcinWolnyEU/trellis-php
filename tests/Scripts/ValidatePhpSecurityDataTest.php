<?php

declare(strict_types=1);

use Trellis\Scripts\JsonSchema;
use Trellis\Scripts\ValidatePhpSecurityData;
use Trellis\Tests\Support\TempDir;

require_once __DIR__ . '/../../scripts/security/validate-php-security-data.php';

const SECURITY_DATA = __DIR__ . '/../../src/PhpSecurity/data';
const SECURITY_SCHEMAS = __DIR__ . '/../../scripts/security/data';

/** Copy the real data files into a temp dir, apply a mutation to each decoded file, and validate. */
function validateMutated(string $dir, ?callable $cves = null, ?callable $lifetimes = null): array
{
    foreach (['php-cves' => $cves, 'php-lifetimes' => $lifetimes] as $name => $mutate) {
        $data = json_decode((string) file_get_contents(SECURITY_DATA . "/{$name}.json"), true);
        if ($mutate !== null) {
            $data = $mutate($data);
        }
        file_put_contents("{$dir}/{$name}.json", json_encode($data));
    }

    return ValidatePhpSecurityData::validate($dir, SECURITY_SCHEMAS);
}

/** @param list<string> $errors */
function sortedErrors(array $errors): array
{
    sort($errors);

    return $errors;
}

function schemaOf(string $json): stdClass
{
    return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
}

beforeEach(function () {
    $this->dir = TempDir::create('trellis-secdata-');
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('check:security-data', function () {
    test('accepts the committed datasets', function () {
        expect(ValidatePhpSecurityData::validate(SECURITY_DATA, SECURITY_SCHEMAS))->toBe([])
            ->and(validateMutated($this->dir))->toBe([]);
    });

    test('rejects a malformed CVE id, an unknown type and a missing name', function () {
        $errors = validateMutated($this->dir, function (array $data): array {
            $data['entries'][0]['cve'] = 'CVE-26-1';
            $data['entries'][1]['type'] = 'Wizardry';
            unset($data['entries'][2]['name']);

            return $data;
        });

        expect(implode("\n", $errors))->toContain('php-cves.json /entries/0/cve: must match')
            ->and(implode("\n", $errors))->toContain('/entries/1/type: must be one of')
            ->and(implode("\n", $errors))->toContain('/entries/2: missing required property `name`');
    });

    test('rejects entries without any identifier and unknown keys', function () {
        $errors = validateMutated($this->dir, function (array $data): array {
            unset($data['entries'][0]['cve'], $data['entries'][0]['ghsa']);
            $data['entries'][1]['surprise'] = true;

            return $data;
        });

        expect(implode("\n", $errors))->toContain('/entries/0: must match at least one of the alternatives')
            ->and(implode("\n", $errors))->toContain('/entries/1/surprise: additional property is not allowed');
    });

    test('rejects a malformed range, an out-of-branch bound and an unsatisfiable range', function () {
        $errors = validateMutated($this->dir, function (array $data): array {
            $data['entries'][0]['affected'] = [
                '8.3' => [['<' => '8.3']],
                '8.4' => [['<' => '8.5.1']],
                '8.2' => [['>=' => '8.2.9', '<' => '8.2.3']],
            ];
            $data['entries'][1]['affected'] = ['eight' => [['<' => '8.3.1']], '8.1' => [['~' => '8.1.1']]];

            return $data;
        });
        $text = implode("\n", $errors);

        expect($text)->toContain('/entries/0/affected/8.3/0/<: must match')
            ->and($text)->toContain('/entries/1/affected/eight')
            ->and($text)->toContain('/entries/1/affected/8.1/0/~0: additional property is not allowed');
        // Schema-valid but semantically wrong: checked in a second pass.
        $semantic = validateMutated($this->dir, function (array $data): array {
            $data['entries'][0]['affected'] = ['8.4' => [['<' => '8.5.1']], '8.2' => [['>=' => '8.2.9', '<' => '8.2.3']]];

            return $data;
        });
        expect(implode("\n", $semantic))->toContain('8.5.1 (')->toContain('is outside branch 8.4')
            ->and(implode("\n", $semantic))->toContain('lower bound 8.2.9 is not below upper bound 8.2.3');
    });

    test('rejects a severity rating next to a score, an out-of-range score and an orphan classification', function () {
        $errors = validateMutated($this->dir, function (array $data): array {
            $data['entries'][0]['severity'] = 9.8;
            $data['entries'][0]['severityRating'] = 'High';
            $data['entries'][1]['severity'] = 11;
            unset($data['entries'][2]['type']);
            $data['entries'][2]['classification'] = 'curated';

            return $data;
        });
        $text = implode("\n", $errors);

        expect($text)->toContain('/entries/0: must not match the forbidden schema')
            ->and($text)->toContain('/entries/1/severity: must be <= 10')
            ->and($text)->toContain('property `classification` requires `type`');
    });

    test('rejects inconsistent count, latestPublished, duplicates and ordering', function () {
        $errors = validateMutated($this->dir, function (array $data): array {
            $data['count'] = 5;
            $data['latestPublished'] = '1999-01-01';
            $data['entries'][1]['cve'] = $data['entries'][0]['cve'] ?? 'CVE-2026-1';
            $data['entries'] = array_reverse($data['entries']);

            return $data;
        });
        $text = implode("\n", $errors);

        expect($text)->toContain('/count: is 5 but there are')
            ->and($text)->toContain('/latestPublished: must equal')
            ->and($text)->toContain('out of order');
    });

    test('rejects lifetimes with misordered dates, unsorted branches and branches below 5.4', function () {
        $errors = validateMutated($this->dir, null, function (array $data): array {
            $data['versions']['7.4']['activeSupport'] = '2018-01-01';
            $data['versions']['8.0']['eol'] = '2020-01-01';
            $data['versions'] = array_reverse($data['versions']);
            $data['versions']['5.3'] = $data['versions']['5.4'];

            return $data;
        });
        $text = implode("\n", $errors);

        expect($text)->toContain('php-lifetimes.json /versions/5.3')
            ->and($text)->toContain('php-lifetimes.json');

        $ordered = validateMutated($this->dir, null, function (array $data): array {
            $data['versions']['7.4']['activeSupport'] = '2018-01-01';
            $data['versions']['8.0']['eol'] = '2020-01-01';
            $data['versions'] = array_reverse($data['versions']);

            return $data;
        });
        expect(implode("\n", $ordered))->toContain('branches must be sorted ascending')
            ->and(implode("\n", $ordered))->toContain('/versions/7.4: activeSupport must come after initialRelease')
            ->and(implode("\n", $ordered))->toContain('/versions/8.0: eol must not come before activeSupport');
    });

    test('reports missing and unparseable files instead of crashing', function () {
        file_put_contents("{$this->dir}/php-cves.json", '{ nope');
        $errors = ValidatePhpSecurityData::validate($this->dir, SECURITY_SCHEMAS);

        expect(implode("\n", $errors))->toContain('php-cves.json /:')
            ->and(implode("\n", $errors))->toContain('php-lifetimes.json /: cannot read');
    });

    test('keeps the schema type enum equal to the code vocabulary', function () {
        copy(SECURITY_SCHEMAS . '/php-lifetimes.schema.json', "{$this->dir}/php-lifetimes.schema.json");
        $schema = json_decode((string) file_get_contents(SECURITY_SCHEMAS . '/php-cves.schema.json'), true);
        $schema['$defs']['entry']['properties']['type']['enum'][] = 'Alchemy';
        file_put_contents("{$this->dir}/php-cves.schema.json", json_encode($schema));
        copy(SECURITY_DATA . '/php-cves.json', "{$this->dir}/php-cves.json");
        copy(SECURITY_DATA . '/php-lifetimes.json', "{$this->dir}/php-lifetimes.json");

        expect(implode("\n", ValidatePhpSecurityData::validate($this->dir, $this->dir)))
            ->toContain('must equal Trellis\PhpSecurity\Database::TYPES');
    });
});

describe('JsonSchema', function () {
    test('validates types, enums, bounds and nested paths with JSON pointers', function () {
        $schema = schemaOf('{"type":"object","required":["a"],"additionalProperties":false,"properties":{
            "a":{"type":"integer","minimum":1,"maximum":3},
            "b":{"enum":["x","y"]},
            "c":{"type":"array","minItems":1,"uniqueItems":true,"items":{"type":"string","minLength":2,"maxLength":3,"pattern":"^[a-z]+$"}},
            "d":{"type":["string","null"],"format":"date"}}}');

        expect(JsonSchema::validate(json_decode('{"a":2,"b":"x","c":["ab","cd"],"d":"2026-02-28"}'), $schema))->toBe([])
            ->and(JsonSchema::validate(json_decode('{"a":2,"d":null}'), $schema))->toBe([])
            ->and(sortedErrors(JsonSchema::validate(json_decode('{"a":0,"b":"z","c":["a","ab","ab","ABC"],"d":"2026-02-30","e":1}'), $schema)))->toBe([
                '/a: must be >= 1',
                '/b: must be one of ["x","y"]',
                '/c/0: must be at least 2 characters',
                '/c/3: must match /^[a-z]+$/',
                '/c: items must be unique',
                '/d: must be a valid date',
                '/e: additional property is not allowed',
            ]);
    });

    test('distinguishes an empty object from an empty array', function () {
        $schema = schemaOf('{"type":"object"}');

        expect(JsonSchema::validate(json_decode('{}'), $schema))->toBe([])
            ->and(JsonSchema::validate(json_decode('[]'), $schema))->toBe(['/: must be of type object, got array']);
    });

    test('supports $ref, patternProperties, propertyNames, dependentRequired, allOf, oneOf and not', function () {
        $schema = schemaOf('{"$defs":{"n":{"type":"number"}},
            "type":"object","propertyNames":{"pattern":"^[a-z0-9]+$"},
            "patternProperties":{"^num":{"$ref":"#/$defs/n"}},
            "dependentRequired":{"x":["y"]},
            "allOf":[{"not":{"required":["bad"]}}],
            "oneOf":[{"required":["x"]},{"required":["num1"]}]}');

        expect(JsonSchema::validate(json_decode('{"num1":1.5}'), $schema))->toBe([])
            ->and(sortedErrors(JsonSchema::validate(json_decode('{"num1":"s","x":1,"bad":1,"Up":1}'), $schema)))->toBe([
                '/: must match exactly one alternative (matched 2)',
                '/: must not match the forbidden schema',
                '/: property `x` requires `y`',
                '/Up: must match /^[a-z0-9]+$/',
                '/num1: must be of type number, got string',
            ]);
    });

    test('refuses keywords it does not enforce so a schema cannot hide an unchecked rule', function () {
        expect(fn() => JsonSchema::validate(1, schemaOf('{"multipleOf":2}')))->toThrow(LogicException::class, 'unsupported JSON Schema keyword `multipleOf`')
            ->and(fn() => JsonSchema::validate('x', schemaOf('{"format":"email"}')))->toThrow(LogicException::class, 'unsupported JSON Schema format')
            ->and(fn() => JsonSchema::validate(1, schemaOf('{"$ref":"other.json"}')))->toThrow(LogicException::class, 'only local')
            ->and(fn() => JsonSchema::validate(1, schemaOf('{"$ref":"#/nope"}')))->toThrow(LogicException::class, 'unresolvable')
            ->and(fn() => JsonSchema::validate(1, schemaOf('{"type":"decimal"}')))->toThrow(LogicException::class, 'unsupported JSON Schema type');
    });
});
