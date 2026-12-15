<?php

declare(strict_types=1);

namespace Pest\Support;

use DOMDocument;
use LibXMLError;
use Pest\Exceptions\InvalidArgumentException;

/**
 * @internal
 */
final class XmlSchema
{
    /**
     * @return list<string>
     */
    public static function violations(DOMDocument|string $xml, string $schema): array
    {
        $schemaPath = realpath($schema);

        if ($schemaPath === false || ! is_file($schemaPath)) {
            throw new InvalidArgumentException(sprintf('The schema [%s] does not exist.', $schema));
        }

        $loader = new LocalSchemaLoader(dirname($schemaPath));
        $usedInternalErrors = libxml_use_internal_errors(true);
        $queuedErrors = count(libxml_get_errors());
        $previousLoader = libxml_get_external_entity_loader();

        libxml_set_external_entity_loader($loader);

        try {
            $document = self::document($xml);

            if (! $document instanceof DOMDocument) {
                return self::loadingErrors($queuedErrors);
            }

            $schemaIsValid = self::validate($document, $schemaPath);
            $errors = self::errorsSince($queuedErrors);

            self::ensureEachImportIsLocal($loader, $schema, $schemaPath);

            if (! $schemaIsValid) {
                throw new InvalidArgumentException(sprintf("The schema [%s] is not valid:\n%s", $schema, implode("\n", $errors)));
            }

            return $errors;
        } finally {
            libxml_set_external_entity_loader($previousLoader);
            libxml_use_internal_errors($usedInternalErrors);
        }
    }

    private static function document(DOMDocument|string $xml): ?DOMDocument
    {
        if ($xml instanceof DOMDocument) {
            return $xml;
        }

        $document = new DOMDocument;

        return $xml !== '' && $document->loadXML($xml, LIBXML_NONET) ? $document : null;
    }

    private static function validate(DOMDocument $document, string $schemaPath): bool
    {
        $schemaIsValid = true;

        set_error_handler(function (int $level, string $message) use (&$schemaIsValid): bool {
            if (str_contains($message, 'Invalid Schema')) {
                $schemaIsValid = false;
            }

            return true;
        }, E_WARNING);

        try {
            $document->schemaValidate($schemaPath, LIBXML_NONET);
        } finally {
            restore_error_handler();
        }

        return $schemaIsValid;
    }

    private static function ensureEachImportIsLocal(LocalSchemaLoader $loader, string $schema, string $schemaPath): void
    {
        $unresolved = $loader->unresolved()[0] ?? null;

        if ($unresolved === null) {
            return;
        }

        if (! LocalSchemaLoader::isRemote($unresolved)) {
            throw new InvalidArgumentException(sprintf('The schema [%s] imports [%s], and that file does not exist.', $schema, $unresolved));
        }

        throw new InvalidArgumentException(sprintf(
            'The schema [%s] imports [%s]. Put the file [%s] in [%s], because Pest loads no schema from the network.',
            $schema,
            $unresolved,
            basename((string) parse_url($unresolved, PHP_URL_PATH)),
            dirname($schemaPath),
        ));
    }

    /**
     * @return list<string>
     */
    private static function loadingErrors(int $queuedErrors): array
    {
        $errors = self::errorsSince($queuedErrors);

        return $errors === [] ? ['The XML is empty.'] : $errors;
    }

    /**
     * @return list<string>
     */
    private static function errorsSince(int $queuedErrors): array
    {
        return self::messages(array_slice(libxml_get_errors(), $queuedErrors));
    }

    /**
     * @param  array<int, LibXMLError>  $errors
     * @return list<string>
     */
    private static function messages(array $errors): array
    {
        return array_values(array_map(
            fn (LibXMLError $error): string => sprintf('line %d: %s', $error->line, trim($error->message)),
            $errors,
        ));
    }
}
