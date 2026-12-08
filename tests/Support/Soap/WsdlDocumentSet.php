<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;

/**
 * Downloads a WSDL together with every document it references and stores the
 * set with local file names, so SoapClient and libxml can load it offline.
 */
final class WsdlDocumentSet
{
    public const string ROOT_FILE = 'ShippingService.wsdl';

    private const string WSDL_NS = 'http://schemas.xmlsoap.org/wsdl/';

    private const string XSD_NS = 'http://www.w3.org/2001/XMLSchema';

    /**
     * @param  array<string, string>  $documents  local file name => pretty-printed XML
     * @param  array<string, string>  $sources  local file name => source URL
     */
    private function __construct(
        public readonly array $documents,
        public readonly array $sources,
    ) {}

    public static function download(string $rootUrl): self
    {
        $queue = [$rootUrl];
        $names = [$rootUrl => self::ROOT_FILE];
        $documents = [];
        $sources = [];

        while ($queue !== []) {
            $url = array_shift($queue);
            $dom = self::load(self::fetch($url), $url);

            foreach (self::references($dom) as $attribute) {
                $target = $attribute->value;

                if (! isset($names[$target])) {
                    $names[$target] = self::localName($target);
                    $queue[] = $target;
                }

                $attribute->value = $names[$target];
            }

            $documents[$names[$url]] = self::pretty($dom);
            $sources[$names[$url]] = $url;
        }

        ksort($documents);
        ksort($sources);

        return new self($documents, $sources);
    }

    /** The set bundled with the package in resources/wsdl. */
    public static function bundled(): self
    {
        return self::fromDirectory(CapturingSoapClient::wsdlDirectory());
    }

    public static function fromDirectory(string $directory): self
    {
        $documents = [];

        foreach (glob(rtrim($directory, '/\\').'/*.{wsdl,xsd}', GLOB_BRACE) ?: [] as $path) {
            $documents[basename($path)] = str_replace("\r\n", "\n", (string) file_get_contents($path));
        }

        ksort($documents);

        return new self($documents, []);
    }

    public function writeTo(string $directory): void
    {
        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            throw new RuntimeException("Cannot create {$directory}.");
        }

        foreach ($this->documents as $name => $xml) {
            file_put_contents($directory.DIRECTORY_SEPARATOR.$name, $xml);
        }
    }

    /**
     * Replace the production or sandbox endpoint base URL with a placeholder, so
     * sets from different hosts can be compared.
     */
    public function withNormalisedHost(): self
    {
        return new self(
            array_map(
                static fn (string $xml): string => (string) preg_replace(
                    '#https?://[a-z0-9.-]+(?::\d+)?(?:/DataService)?/Post\.Webservice/#i',
                    'https://plc-host/Post.Webservice/',
                    $xml,
                ),
                $this->documents,
            ),
            $this->sources,
        );
    }

    /**
     * Compare this (bundled) set with another (downloaded) set.
     *
     * @return list<string> one readable diff per differing document
     */
    public function differencesTo(self $other): array
    {
        $differences = [];

        foreach (array_unique([...array_keys($this->documents), ...array_keys($other->documents)]) as $name) {
            $mine = $this->documents[$name] ?? null;
            $theirs = $other->documents[$name] ?? null;

            if ($mine === null || $theirs === null) {
                $differences[] = $mine === null
                    ? "{$name} is new in the downloaded set"
                    : "{$name} is missing from the downloaded set";

                continue;
            }

            if ($mine !== $theirs) {
                $differences[] = $name.":\n".self::lineDiff($mine, $theirs);
            }
        }

        return $differences;
    }

    private static function fetch(string $url): string
    {
        $context = stream_context_create(['http' => ['timeout' => 30, 'user_agent' => 'laravel-post-plc-contract-tests']]);
        $body = @file_get_contents($url, false, $context);

        if ($body === false || $body === '') {
            throw new RuntimeException("Cannot download {$url}.");
        }

        return $body;
    }

    private static function load(string $xml, string $url): DOMDocument
    {
        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = false;

        if (! $dom->loadXML($xml)) {
            throw new RuntimeException("{$url} is not well-formed XML.");
        }

        return $dom;
    }

    /** @return list<\DOMAttr> */
    private static function references(DOMDocument $dom): array
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('wsdl', self::WSDL_NS);
        $xpath->registerNamespace('xsd', self::XSD_NS);

        $attributes = [];

        foreach ($xpath->query('//wsdl:import/@location | //xsd:import/@schemaLocation | //xsd:include/@schemaLocation') ?: [] as $attribute) {
            $attributes[] = $attribute;
        }

        /** @var list<\DOMAttr> $attributes */
        return $attributes;
    }

    private static function localName(string $url): string
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        parse_str($query, $parameters);

        foreach (['wsdl', 'xsd'] as $kind) {
            if (isset($parameters[$kind]) && is_string($parameters[$kind]) && preg_match('/^[a-z0-9]+$/i', $parameters[$kind])) {
                return "ShippingService.{$parameters[$kind]}.{$kind}";
            }
        }

        throw new RuntimeException("No local file name for {$url}.");
    }

    private static function pretty(DOMDocument $dom): string
    {
        $dom->formatOutput = true;
        $root = $dom->documentElement;

        if (! $root instanceof DOMElement) {
            throw new RuntimeException('Document has no root element.');
        }

        return str_replace("\r\n", "\n", (string) $dom->saveXML());
    }

    private static function lineDiff(string $expected, string $actual): string
    {
        $diff = (new Differ(new UnifiedDiffOutputBuilder("--- bundled\n+++ downloaded\n", true)))->diff($expected, $actual);
        $lines = explode("\n", $diff);

        return implode("\n", count($lines) > 200 ? [...array_slice($lines, 0, 200), '... ('.(count($lines) - 200).' more lines)'] : $lines);
    }
}
