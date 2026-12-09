<?php

declare(strict_types=1);

use AlexanderPoellmann\LaravelPostPlc\Casts\SoapCollectionCast;
use AlexanderPoellmann\LaravelPostPlc\Tests\Support\Soap\CapturingSoapClient;
use Spatie\LaravelData\Attributes\WithCast;

const PLC_XSD_NAMESPACE = 'http://www.w3.org/2001/XMLSchema';

/**
 * Every #[WithCast(SoapCollectionCast::class, '<item>')] in src/.
 *
 * @return array<string, array{class: class-string, property: string, item: string}>
 */
function soapCollectionCasts(): array
{
    $source = dirname(__DIR__, 2).'/src';
    $casts = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($source) + 1, -4);
        $class = 'AlexanderPoellmann\\LaravelPostPlc\\'.str_replace(['/', '\\'], '\\', $relative);

        if (! class_exists($class)) {
            continue;
        }

        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            foreach ($property->getAttributes(WithCast::class) as $attribute) {
                $arguments = $attribute->getArguments();
                $castClass = $arguments['castClass'] ?? $arguments[0] ?? null;

                if ($castClass !== SoapCollectionCast::class) {
                    continue;
                }

                $item = $arguments['itemName'] ?? $arguments[1] ?? null;
                $casts[(new ReflectionClass($class))->getShortName().'::$'.$property->getName()] = [
                    'class' => $class,
                    'property' => $property->getName(),
                    'item' => (string) $item,
                ];
            }
        }
    }

    ksort($casts);

    return $casts;
}

/** @return array<string, DOMXPath> target namespace => schema */
function plcSchemas(): array
{
    static $schemas = null;

    if ($schemas !== null) {
        return $schemas;
    }

    $schemas = [];

    foreach (glob(CapturingSoapClient::wsdlDirectory().'/*.xsd') ?: [] as $path) {
        $document = new DOMDocument;
        $document->load($path);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('xs', PLC_XSD_NAMESPACE);
        $schemas[$document->documentElement?->getAttribute('targetNamespace') ?? ''] = $xpath;
    }

    return $schemas;
}

/**
 * The XSD complex type that a DTO represents: a named type of the same name,
 * or the anonymous type of the `<Operation>Response` element for an `<Operation>Result` DTO.
 */
function complexTypeFor(string $shortName): ?DOMElement
{
    $schema = plcSchemas()['http://post.ondot.at'];
    $named = $schema->query(sprintf('/xs:schema/xs:complexType[@name="%s"]', $shortName))?->item(0);

    if ($named instanceof DOMElement) {
        return $named;
    }

    if (str_ends_with($shortName, 'Result')) {
        $response = substr($shortName, 0, -6).'Response';
        $anonymous = $schema->query(sprintf('/xs:schema/xs:element[@name="%s"]/xs:complexType', $response))?->item(0);

        if ($anonymous instanceof DOMElement) {
            return $anonymous;
        }
    }

    return null;
}

/**
 * Resolve the element `$element` inside `$type` to its ArrayOf… type and return
 * [type name, item element name, "file:line" of the item element].
 *
 * @return array{0: string, 1: string, 2: string}|null
 */
function arrayItemOf(DOMElement $type, string $element): ?array
{
    $declaration = null;

    foreach ($type->getElementsByTagNameNS(PLC_XSD_NAMESPACE, 'element') as $candidate) {
        if ($candidate->getAttribute('name') === $element) {
            $declaration = $candidate;

            break;
        }
    }

    if ($declaration === null) {
        return null;
    }

    [$prefix, $local] = array_pad(explode(':', $declaration->getAttribute('type'), 2), -2, '');
    $namespace = $declaration->lookupNamespaceURI($prefix === '' ? null : $prefix);
    $schema = plcSchemas()[$namespace] ?? null;
    $arrayType = $schema?->query(sprintf('/xs:schema/xs:complexType[@name="%s"]', $local))?->item(0);

    if (! $arrayType instanceof DOMElement) {
        return null;
    }

    $items = $schema->query('xs:sequence/xs:element[@maxOccurs="unbounded"]', $arrayType);

    if ($items === false || $items->length !== 1 || ! $items->item(0) instanceof DOMElement) {
        return null;
    }

    $itemElement = $items->item(0);

    return [$local, $itemElement->getAttribute('name'), basename((string) $itemElement->ownerDocument?->documentURI).':'.$itemElement->getLineNo()];
}

it('finds the SoapCollectionCast item names the package relies on', function (): void {
    expect(array_unique(array_column(soapCollectionCasts(), 'item')))
        ->toContain('ColloRow', 'ColloCodeRow', 'ColloArticleRow', 'string', 'AdditionalInformationResult', 'CancelShipmentResult', 'CarrierServiceRow', 'PickupDateTimeWindowRow', 'ErrorRow')
        ->and(soapCollectionCasts())->toHaveKeys([
            'CarrierServiceRow::$FeatureList',
            'CancelShipmentsResult::$CancelShipmentsResult',
            'GetAllowedServicesForCountryResult::$GetAllowedServicesForCountryResult',
            'GetAvailableTimeWindowsForPickupOrderResult::$GetAvailableTimeWindowsForPickupOrderResult',
            'PerformEndOfDaySelectResult::$errorList',
        ]);
});

it('unwraps each SOAP collection by the item element of its ArrayOf type', function (string $class, string $property, string $item): void {
    $shortName = (new ReflectionClass($class))->getShortName();
    $type = complexTypeFor($shortName);

    expect($type)->not->toBeNull("No XSD complex type corresponds to {$shortName}.");

    $array = arrayItemOf($type, $property);

    expect($array)->not->toBeNull("{$shortName}.{$property} is not an ArrayOf… element in the PLC schema.");

    [$arrayType, $expected, $line] = $array;

    expect($item)->toBe($expected, "{$shortName}::\${$property} unwraps '{$item}', but {$arrayType} ({$line}) names its items '{$expected}'.");
})->with(fn (): array => soapCollectionCasts());
