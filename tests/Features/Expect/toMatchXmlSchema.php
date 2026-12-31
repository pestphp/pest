<?php

declare(strict_types=1);

use Pest\Exceptions\InvalidArgumentException;
use Pest\Exceptions\InvalidExpectationValue;
use Pest\Support\LocalSchemaLoader;
use Pest\Support\XmlSchema;
use PHPUnit\Framework\ExpectationFailedException;

function invoiceXml(string $taxId = '5261040828', string $total = '1230.00'): string
{
    return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <Invoice xmlns="http://example.invalid/invoice">
            <TaxId>{$taxId}</TaxId>
            <Total>{$total}</Total>
        </Invoice>
        XML;
}

test('a valid invoice passes', function (): void {
    expect(invoiceXml())->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
});

test('a DOMDocument passes', function (): void {
    $document = new DOMDocument;
    $document->loadXML(invoiceXml());

    expect($document)->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
});

test('an invalid invoice fails with each violation and its line', function (): void {
    try {
        expect(invoiceXml(taxId: '0261040828', total: '1230,00'))->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
    } catch (ExpectationFailedException $exception) {
        expect($exception->getMessage())->toStartWith('The XML does not match the schema [')
            ->and($exception->getComparisonFailure()?->getActual())->toBe([
                "line 3: Element '{http://example.invalid/invoice}TaxId': [facet 'pattern'] The value '0261040828' is not accepted by the pattern '[1-9]\\d{9}'.",
                "line 4: Element '{http://example.invalid/invoice}Total': '1230,00' is not a valid value of the atomic type '{http://example.invalid/types}TAmount'.",
            ]);

        return;
    }

    $this->fail('The invoice matched the schema.');
});

test('an amount with three decimal places fails', function (): void {
    expect(invoiceXml(total: '1230.001'))->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
})->throws(ExpectationFailedException::class);

test('xml that is not well formed fails', function (string $xml): void {
    expect($xml)->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
})->with([
    'unclosed element' => ['<Invoice><TaxId>'],
    'empty' => [''],
])->throws(ExpectationFailedException::class);

test('failures with custom message', function (): void {
    expect(invoiceXml(total: 'zero'))->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'), 'the invoice is not valid');
})->throws(ExpectationFailedException::class, 'the invoice is not valid');

test('not passes for an invalid invoice', function (): void {
    expect(invoiceXml(total: 'zero'))->not->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
});

test('not fails for a valid invoice', function (): void {
    expect(invoiceXml())->not->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
})->throws(ExpectationFailedException::class);

test('an import from the network is refused when no local file has its name', function (): void {
    expect(invoiceXml())->toMatchXmlSchema(fixture('XmlSchema/missing-import.xsd'));
})->throws(InvalidArgumentException::class, 'imports [http://schemas.example.invalid/2026/01/CountryCodes.xsd]. Put the file [CountryCodes.xsd] in [');

test('a missing local import is refused even when a sibling schema has its file name', function (string $schema, string $import): void {
    $missing = dirname(fixture('XmlSchema/invoice.xsd')).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $import);

    expect(fn (): mixed => expect(invoiceXml())->toMatchXmlSchema(fixture("XmlSchema/{$schema}")))
        ->toThrow(InvalidArgumentException::class)
        ->toThrow("imports [{$missing}], and that file does not exist.");
})->with([
    'beside the declaring schema' => ['missing-nested-import.xsd', 'v2/types.xsd'],
    'beside the main schema' => ['missing-deep-import.xsd', 'v1/v3/amount.xsd'],
]);

test('a nested import resolves from the directory of the schema that declares it', function (string $total, bool $matches): void {
    $xml = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <Invoice xmlns="http://example.invalid/invoice"><Total>{$total}</Total></Invoice>
        XML;

    $matches
        ? expect($xml)->toMatchXmlSchema(fixture('XmlSchema/nested-import.xsd'))
        : expect($xml)->not->toMatchXmlSchema(fixture('XmlSchema/nested-import.xsd'));
})->with([
    'two decimal places' => ['1230.50', true],
    'three decimal places' => ['1230.505', false],
]);

test('a local import that libxml gives as a file URI resolves', function (string $scheme): void {
    $path = fixture('XmlSchema/types.xsd');
    $uri = $scheme.'/'.ltrim(str_replace(DIRECTORY_SEPARATOR, '/', $path), '/');

    expect(new LocalSchemaLoader(dirname($path))(null, $uri, []))->toBe($path);
})->with([
    'one slash' => ['file:'],
    'three slashes' => ['file://'],
]);

test('the errors that libxml queued before the validation stay in its queue', function (): void {
    $usedInternalErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();
    (new DOMDocument)->loadXML('<Unclosed>');
    $queued = libxml_get_errors();

    try {
        expect(XmlSchema::violations(invoiceXml(total: 'zero'), fixture('XmlSchema/invoice.xsd')))->toHaveCount(1)
            ->and(array_slice(libxml_get_errors(), 0, count($queued)))->toEqual($queued);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($usedInternalErrors);
    }
});

test('the validation leaves no error in the queue when libxml does not queue errors', function (): void {
    $usedInternalErrors = libxml_use_internal_errors(false);

    try {
        expect(XmlSchema::violations(invoiceXml(total: 'zero'), fixture('XmlSchema/invoice.xsd')))->toHaveCount(1)
            ->and(libxml_use_internal_errors())->toBeFalse()
            ->and(libxml_get_errors())->toBeEmpty();
    } finally {
        libxml_use_internal_errors($usedInternalErrors);
    }
});

test('a document that fails the validation without a libxml error fails', function (): void {
    $document = new class extends DOMDocument
    {
        public function schemaValidate(string $filename, int $flags = 0): bool
        {
            return false;
        }
    };
    $document->loadXML(invoiceXml());

    try {
        expect($document)->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
    } catch (ExpectationFailedException $exception) {
        expect($exception->getComparisonFailure()?->getActual())->toBe(['The validation failed, and libxml gave no reason.']);

        return;
    }

    $this->fail('The document matched the schema.');
});

test('not passes for a document that fails the validation without a libxml error', function (): void {
    $document = new class extends DOMDocument
    {
        public function schemaValidate(string $filename, int $flags = 0): bool
        {
            return false;
        }
    };
    $document->loadXML(invoiceXml());

    expect($document)->not->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
});

test('a document that passes the validation passes even when libxml queued an error', function (): void {
    $document = new class extends DOMDocument
    {
        public function schemaValidate(string $filename, int $flags = 0): bool
        {
            (new DOMDocument)->loadXML('<Unclosed>');

            return true;
        }
    };
    $document->loadXML(invoiceXml());

    expect($document)->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
});

test('a schema that is not valid is refused', function (): void {
    expect(invoiceXml())->toMatchXmlSchema(fixture('XmlSchema/broken.xsd'));
})->throws(InvalidArgumentException::class, 'is not valid:');

test('a schema that does not exist is refused', function (): void {
    expect(invoiceXml())->toMatchXmlSchema('missing.xsd');
})->throws(InvalidArgumentException::class, 'The schema [missing.xsd] does not exist.');

test('a value that is not xml is refused', function (): void {
    expect(['Invoice'])->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'));
})->throws(InvalidExpectationValue::class, 'This expectation may only be used on a value of type [string|DOMDocument].');

test('the external entity loader of libxml comes back after the validation', function (): void {
    $loader = fn (?string $publicId, string $systemId, array $context): ?string => null;
    libxml_set_external_entity_loader($loader);

    expect(invoiceXml())->toMatchXmlSchema(fixture('XmlSchema/invoice.xsd'))
        ->and(libxml_get_external_entity_loader())->toBe($loader);

    libxml_set_external_entity_loader(null);
});
