<?php

declare(strict_types=1);

namespace Tests\Unit\Xml;

use App\Domain\Exception\XmlSecurityException;
use App\Infrastructure\Xml\HardenedXmlParser;
use DOMDocument;
use PHPUnit\Framework\TestCase;

final class HardenedXmlParserTest extends TestCase
{
    private function fixturePath(string $relativePath): string
    {
        return dirname(__DIR__, 3) . '/tests/Fixtures/' . $relativePath;
    }

    private function readFixture(string $relativePath): string
    {
        $contents = file_get_contents($this->fixturePath($relativePath));
        self::assertIsString($contents, 'Missing fixture: ' . $relativePath);

        return $contents;
    }

    public function testValidUnegActaXmlPassesAntiXxeAndXsdValidation(): void
    {
        $parser = new HardenedXmlParser();

        $domRegular = $parser->validateActaUneg($this->readFixture('valid/acta-academica-uneg.xml'));
        self::assertInstanceOf(DOMDocument::class, $domRegular);
        self::assertSame('actaAcademica', $domRegular->documentElement?->localName);
        self::assertSame('2026-I', $domRegular->documentElement?->getAttribute('lapso'));
        self::assertFalse($domRegular->resolveExternals);
        self::assertFalse($domRegular->substituteEntities);

        $domEspeciales = $parser->validateActaUneg($this->readFixture('valid/acta-academica-uneg-especiales.xml'));
        self::assertSame('Ciudad Bolívar', $domEspeciales->documentElement?->getAttribute('sede'));
    }

    public function testValidExternalHeterogeneousXmlParsesSafelyWithoutXsd(): void
    {
        $parser = new HardenedXmlParser();

        $dom = $parser->parse($this->readFixture('valid/ext_lms-v2-external.xml'));

        self::assertSame('externalAcademicReport', $dom->documentElement?->localName);
        self::assertSame('0-20', $dom->documentElement?->getAttribute('scale'));
        self::assertFalse($dom->resolveExternals);
        self::assertFalse($dom->substituteEntities);
    }

    public function testRejectsXxeDoctypeAndEntityBeforeParsing(): void
    {
        $parser = new HardenedXmlParser();
        $xxe = $this->readFixture('hostile/xxe-doctype-entity.xml');

        try {
            $parser->validateActaUneg($xxe);
            self::fail('Expected XmlSecurityException for XXE payload.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(400, $exception->getHttpStatusHint());
            self::assertSame('xxe_forbidden_construct', $exception->getReasonCode());
        }
    }

    public function testRejectsBillionLaughsEntityExpansionPayload(): void
    {
        $parser = new HardenedXmlParser();
        $billionLaughs = $this->readFixture('hostile/xxe-billion-laughs.xml');

        try {
            $parser->parse($billionLaughs);
            self::fail('Expected XmlSecurityException for Billion Laughs payload.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(400, $exception->getHttpStatusHint());
            self::assertSame('xxe_forbidden_construct', $exception->getReasonCode());
        }
    }

    public function testRejectsCaseInsensitiveDoctypeAndMalformedXml(): void
    {
        $parser = new HardenedXmlParser();

        $lowercaseDoctype = "<?xml version=\"1.0\"?>\n<!doctype root><root />";
        try {
            $parser->parse($lowercaseDoctype);
            self::fail('Expected XmlSecurityException for lowercase <!doctype.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(400, $exception->getHttpStatusHint());
            self::assertSame('xxe_forbidden_construct', $exception->getReasonCode());
        }

        try {
            $parser->parse('<actaAcademica><unclosed></actaAcademica>');
            self::fail('Expected XmlSecurityException for malformed XML.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(400, $exception->getHttpStatusHint());
            self::assertSame('malformed_xml', $exception->getReasonCode());
        }

        try {
            $parser->parse("   \n\t  ");
            self::fail('Expected XmlSecurityException for empty XML.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(400, $exception->getHttpStatusHint());
            self::assertSame('malformed_xml', $exception->getReasonCode());
        }
    }

    public function testRejectsUnegActaMissingCedulaAndInvalidTipoResultadoViaXsd(): void
    {
        $parser = new HardenedXmlParser();

        foreach (['invalid/acta-xml-missing-cedula.xml', 'invalid/acta-xml-invalid-tipo-resultado.xml'] as $fixture) {
            try {
                $parser->validateActaUneg($this->readFixture($fixture));
                self::fail('Expected XSD validation failure for ' . $fixture);
            } catch (XmlSecurityException $exception) {
                self::assertSame(422, $exception->getHttpStatusHint(), $fixture);
                self::assertSame('xsd_validation_failed', $exception->getReasonCode(), $fixture);
                self::assertNotEmpty($exception->getDetails()['xsd_errors'] ?? []);
            }
        }
    }

    public function testRejectsOutOfRangeOrNonNumericNotaDefinitivaViaXsd(): void
    {
        $parser = new HardenedXmlParser();

        foreach (['invalid/acta-xml-nota-14.xml', 'invalid/acta-xml-nota-0.xml', 'invalid/acta-xml-nota-abc.xml'] as $fixture) {
            try {
                $parser->validateActaUneg($this->readFixture($fixture));
                self::fail('Expected XSD validation failure for ' . $fixture);
            } catch (XmlSecurityException $exception) {
                self::assertSame(422, $exception->getHttpStatusHint(), $fixture);
                self::assertSame('xsd_validation_failed', $exception->getReasonCode(), $fixture);
            }
        }
    }

    public function testRejectsPayloadExceedingTwoMebibytesAndAcceptsExactLimit(): void
    {
        $parser = new HardenedXmlParser();
        $maxBytes = HardenedXmlParser::MAX_BYTES;
        self::assertSame(2_097_152, $maxBytes);

        $prefix = '<?xml version="1.0" encoding="UTF-8"?><root>';
        $suffix = '</root>';
        $exactPadding = $maxBytes - strlen($prefix) - strlen($suffix);

        $exactXml = $prefix . str_repeat('a', $exactPadding) . $suffix;
        self::assertSame($maxBytes, strlen($exactXml));
        $dom = $parser->parse($exactXml);
        self::assertSame('root', $dom->documentElement?->localName);

        $oversizedXml = $prefix . str_repeat('a', $exactPadding + 1) . $suffix;
        self::assertSame($maxBytes + 1, strlen($oversizedXml));

        try {
            $parser->parse($oversizedXml);
            self::fail('Expected payloadTooLarge for XML > 2 MiB.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(413, $exception->getHttpStatusHint());
            self::assertSame('payload_too_large', $exception->getReasonCode());
        }
    }

    public function testRejectsXmlExceedingMaximumDepthOf25(): void
    {
        $parser = new HardenedXmlParser();
        $excessiveDepth = $this->readFixture('hostile/xml-excessive-depth.xml');

        try {
            $parser->parse($excessiveDepth);
            self::fail('Expected maxDepthExceeded for 28-level XML.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(400, $exception->getHttpStatusHint());
            self::assertSame('max_depth_exceeded', $exception->getReasonCode());
        }
    }

    public function testAcceptsExactDepthOf25AndForbidsDangerousLibxmlFlagsInSource(): void
    {
        $parser = new HardenedXmlParser();
        $open = '';
        $close = '';
        for ($i = 1; $i <= 25; $i++) {
            $open .= "<n{$i}>";
            $close = "</n{$i}>" . $close;
        }
        $depth25Xml = '<?xml version="1.0" encoding="UTF-8"?>' . $open . 'ok' . $close;

        $dom = $parser->parse($depth25Xml);
        self::assertSame('n1', $dom->documentElement?->localName);

        $sourcePath = dirname(__DIR__, 3) . '/backend/src/Infrastructure/Xml/HardenedXmlParser.php';
        $source = file_get_contents($sourcePath);
        self::assertIsString($source);
        self::assertStringNotContainsString('LIBXML_NOENT', $source);
        self::assertStringNotContainsString('LIBXML_DTDLOAD', $source);
        self::assertStringContainsString('LIBXML_NONET', $source);
        self::assertStringContainsString('LIBXML_COMPACT', $source);

        $parserWithMissingXsd = new HardenedXmlParser(dirname(__DIR__, 3) . '/schemas/xml/non-existent.xsd');
        try {
            $parserWithMissingXsd->validateActaUneg($depth25Xml);
            self::fail('Expected XmlSecurityException when XSD file is missing.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(422, $exception->getHttpStatusHint());
            self::assertSame('xsd_validation_failed', $exception->getReasonCode());
        }
    }
}
