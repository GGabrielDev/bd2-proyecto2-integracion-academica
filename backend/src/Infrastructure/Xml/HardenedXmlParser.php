<?php

declare(strict_types=1);

namespace App\Infrastructure\Xml;

use App\Domain\Exception\XmlSecurityException;
use DOMDocument;
use DOMElement;
use DOMNode;
use LibXMLError;

/**
 * Hardened XML parser and UNEG XSD 1.0 validator blocking XXE, Billion Laughs,
 * oversized payloads (> 2 MiB), and excessive nesting depth (> 25 levels).
 */
final class HardenedXmlParser
{
    public const int MAX_BYTES = 2_097_152;
    public const int MAX_DEPTH = 25;
    public const string ACTA_NAMESPACE = 'https://uneg-academico.local/ns/acta/1.0';

    private readonly string $actaXsdPath;

    public function __construct(?string $actaXsdPath = null)
    {
        $this->actaXsdPath = $actaXsdPath ?? dirname(__DIR__, 4) . '/schemas/xml/acta-academica.xsd';
    }

    /**
     * Parses XML safely with anti-XXE, size, and depth guards without XSD validation.
     */
    public function parse(string $xml): DOMDocument
    {
        $actualBytes = strlen($xml);
        if ($actualBytes > self::MAX_BYTES) {
            throw XmlSecurityException::payloadTooLarge($actualBytes, self::MAX_BYTES);
        }

        if (trim($xml) === '') {
            throw XmlSecurityException::malformedXml(['El documento XML está vacío.']);
        }

        if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $xml, $matches) === 1) {
            throw XmlSecurityException::forbiddenConstruct('<!' . strtoupper($matches[1]));
        }

        $previousErrorHandling = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;

            $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
            $errors = $this->collectLibxmlErrors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorHandling);
        }

        if (!$loaded || $dom->documentElement === null) {
            throw XmlSecurityException::malformedXml($errors);
        }

        $maxDepth = $this->measureElementDepth($dom->documentElement);
        if ($maxDepth > self::MAX_DEPTH) {
            throw XmlSecurityException::maxDepthExceeded(self::MAX_DEPTH);
        }

        return $dom;
    }

    /**
     * Parses XML safely and validates it against schemas/xml/acta-academica.xsd.
     */
    public function validateActaUneg(string $xml): DOMDocument
    {
        $dom = $this->parse($xml);

        if (!is_file($this->actaXsdPath) || !is_readable($this->actaXsdPath)) {
            throw XmlSecurityException::xsdValidationFailed([
                'No se encontró el archivo de esquema XSD institucional.',
            ]);
        }

        $previousErrorHandling = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $isValid = $dom->schemaValidate($this->actaXsdPath);
            $errors = $this->collectLibxmlErrors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorHandling);
        }

        if (!$isValid) {
            throw XmlSecurityException::xsdValidationFailed($errors);
        }

        return $dom;
    }

    private function measureElementDepth(DOMElement $root): int
    {
        $maxDepth = 0;
        /** @var list<array{node: DOMNode, depth: int}> $stack */
        $stack = [['node' => $root, 'depth' => 1]];

        while ($stack !== []) {
            $current = array_pop($stack);
            $depth = $current['depth'];
            if ($depth > $maxDepth) {
                $maxDepth = $depth;
            }

            foreach ($current['node']->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $stack[] = ['node' => $child, 'depth' => $depth + 1];
                }
            }
        }

        return $maxDepth;
    }

    /**
     * @return list<string>
     */
    private function collectLibxmlErrors(): array
    {
        $messages = [];
        foreach (libxml_get_errors() as $error) {
            $messages[] = $this->formatLibxmlError($error);
        }

        return $messages;
    }

    private function formatLibxmlError(LibXMLError $error): string
    {
        return sprintf('Línea %d: %s', $error->line, trim($error->message));
    }
}
