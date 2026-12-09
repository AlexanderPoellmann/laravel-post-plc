<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Policies;

use AlexanderPoellmann\LaravelPostPlc\Configuration\ConfigValue;
use AlexanderPoellmann\LaravelPostPlc\Enums\Features;
use AlexanderPoellmann\LaravelPostPlc\Enums\PostProductCodes;
use AlexanderPoellmann\LaravelPostPlc\Exceptions\InvalidPlcConfiguration;
use AlexanderPoellmann\LaravelPostPlc\Resolvers\AllowedServices;
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\FeatureCode;
use AlexanderPoellmann\LaravelPostPlc\ValueObjects\ProductCode;

final readonly class ServicePolicy
{
    /** @var list<string> */
    private array $enabledProducts;

    /** @var list<string> */
    private array $disabledProducts;

    /** @var array<string, list<string>> */
    private array $disabledFeatures;

    /** @var array<string, string> */
    private array $preferredProducts;

    private ?string $fallbackProduct;

    /**
     * @param  list<string>  $enabledProducts
     * @param  list<string>  $disabledProducts
     * @param  array<string, list<string>>  $disabledFeatures
     * @param  array<string, string>  $preferredProducts
     */
    public function __construct(
        array $enabledProducts = [],
        array $disabledProducts = [],
        array $disabledFeatures = [],
        array $preferredProducts = [],
        ?string $fallbackProduct = null,
    ) {
        $normalizeProduct = static fn (string $code): string => ProductCode::from($code)->value;
        $this->enabledProducts = array_map($normalizeProduct, $enabledProducts);
        $this->disabledProducts = array_map($normalizeProduct, $disabledProducts);

        $features = [];
        foreach ($disabledFeatures as $product => $codes) {
            $key = $product === '*' ? '*' : ProductCode::from($product)->value;
            $features[$key] = array_values(array_unique(array_merge(
                $features[$key] ?? [],
                array_map(static fn (string $code): string => FeatureCode::from($code)->value, $codes),
            )));
        }
        $this->disabledFeatures = $features;

        $preferred = [];
        foreach ($preferredProducts as $country => $product) {
            $preferred[strtoupper(trim($country))] = $normalizeProduct($product);
        }
        $this->preferredProducts = $preferred;
        $this->fallbackProduct = $fallbackProduct === null ? null : $normalizeProduct($fallbackProduct);
    }

    /** @throws InvalidPlcConfiguration when a code in post-plc.capabilities.policy is an array or object, or preferred_products is not keyed by country */
    public static function fromConfig(): self
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('post-plc.capabilities.policy', []);
        $key = 'post-plc.capabilities.policy';
        $fallbackProduct = ConfigValue::string("{$key}.fallback_product", $config['fallback_product'] ?? null);

        return new self(
            enabledProducts: self::stringList("{$key}.enabled_products", $config['enabled_products'] ?? []),
            disabledProducts: self::stringList("{$key}.disabled_products", $config['disabled_products'] ?? []),
            disabledFeatures: self::featureMap("{$key}.disabled_features", $config['disabled_features'] ?? []),
            preferredProducts: self::stringMap("{$key}.preferred_products", $config['preferred_products'] ?? []),
            fallbackProduct: ConfigValue::isBlank($fallbackProduct) ? null : $fallbackProduct,
        );
    }

    public function allowsProduct(AllowedServices $services, PostProductCodes|ProductCode|string|int $product): bool
    {
        $code = ProductCode::from($product)->value;

        if (! $services->allowsProduct($code)) {
            return false;
        }

        if (in_array($code, $this->disabledProducts, true)) {
            return false;
        }

        return $this->enabledProducts === [] || in_array($code, $this->enabledProducts, true);
    }

    public function allowsFeature(
        AllowedServices $services,
        PostProductCodes|ProductCode|string|int $product,
        Features|FeatureCode|string|int $feature,
    ): bool {
        $productCode = ProductCode::from($product)->value;
        $featureCode = FeatureCode::from($feature)->value;

        if (! $this->allowsProduct($services, $productCode) || ! $services->allowsFeature($productCode, $featureCode)) {
            return false;
        }

        $disabled = array_merge(
            $this->disabledFeatures['*'] ?? [],
            $this->disabledFeatures[$productCode] ?? [],
        );

        return ! in_array($featureCode, $disabled, true);
    }

    public function preferredProduct(AllowedServices $services, string $countryCode): ?ProductCode
    {
        $country = strtoupper(trim($countryCode));
        foreach ([$this->preferredProducts[$country] ?? null, $this->preferredProducts['*'] ?? null, $this->fallbackProduct] as $candidate) {
            if ($candidate !== null && $this->allowsProduct($services, $candidate)) {
                return ProductCode::from($candidate);
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function stringList(string $key, mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $strings = [];
        foreach ($values as $index => $value) {
            $strings[] = ConfigValue::string("{$key}.{$index}", $value) ?? '';
        }

        return array_values(array_unique($strings));
    }

    /** @return array<string, string> */
    private static function stringMap(string $key, mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $mapped = [];
        foreach ($values as $country => $value) {
            // A list has no country codes: its keys would be read as countries 0, 1, …
            if (is_int($country)) {
                throw InvalidPlcConfiguration::invalidType($key, 'a map of country code to product', array_is_list($values) ? 'list' : 'array with integer keys');
            }

            $mapped[strtoupper($country)] = ConfigValue::string("{$key}.{$country}", $value) ?? '';
        }

        return $mapped;
    }

    /** @return array<string, list<string>> */
    private static function featureMap(string $key, mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $mapped = [];
        foreach ($values as $product => $features) {
            $mapped[(string) $product] = self::stringList("{$key}.{$product}", $features);
        }

        return $mapped;
    }
}
